<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
ob_start();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'message' => 'Methode nicht erlaubt.']);
    exit;
}

function clean_single_line(?string $value): string {
    $value = trim((string)$value);
    return str_replace(["\r", "\n"], ' ', $value);
}

$vorname = clean_single_line($_POST['vorname'] ?? '');
$nachname = clean_single_line($_POST['nachname'] ?? '');
$firma = clean_single_line($_POST['firma'] ?? '');
$email = clean_single_line($_POST['email'] ?? '');
$phone = clean_single_line($_POST['phone'] ?? '');
$anliegen = clean_single_line($_POST['anliegen'] ?? 'Anfrage');
$kommentare = trim((string)($_POST['kommentare'] ?? ''));

$erlaubte_anliegen = ['Anfrage', 'Bestellung'];
if (!in_array($anliegen, $erlaubte_anliegen, true)) {
    $anliegen = 'Anfrage';
}

$erlaubte_geraete = ['Zybio Z3 CRP', 'Mythic 18', 'Clinitek Status', 'Urisys 1100'];
$geraete_raw = is_array($_POST['geraete'] ?? null) ? $_POST['geraete'] : [];
$geraete = array_values(array_intersect($erlaubte_geraete, array_map('strval', $geraete_raw)));

$erlaubte_formate = ['PDF', 'HL7 V2.6', 'GDT2.1', 'LDT2.x'];
$formate_raw = is_array($_POST['formate'] ?? null) ? $_POST['formate'] : [];
$formate = array_values(array_intersect($erlaubte_formate, array_map('strval', $formate_raw)));

if ($vorname === '' || $nachname === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    http_response_code(400);
    echo json_encode([
        'ok' => false,
        'message' => 'Bitte Vorname, Nachname und eine gültige E-Mail-Adresse angeben.'
    ]);
    exit;
}

// Zugangsdaten aus externer Konfigurationsdatei laden
$dbConfig = require '/volume1/web_config/ulabtool_db.php';

$dbHost = $dbConfig['host'];
$dbName = $dbConfig['name'];
$dbUser = $dbConfig['user'];
$dbPass = $dbConfig['pass'];
$dbCharset = $dbConfig['charset'] ?? 'utf8mb4';

// In ulabtool_db.php eintragen: 'ntfy_topic' => 'dein-geheimes-topic'
$ntfyTopic = $dbConfig['ntfy_topic'] ?? 'ulabtool-kontakt-bitte-aendern';

$geraeteText = !empty($geraete) ? implode(', ', $geraete) : null;
$formateText = !empty($formate) ? implode(', ', $formate) : null;
$firmaVal = $firma !== '' ? $firma : null;
$phoneVal = $phone !== '' ? $phone : null;
$kommentareVal = $kommentare !== '' ? $kommentare : null;

try {
    $dsn = "mysql:host={$dbHost};dbname={$dbName};charset={$dbCharset}";
    $pdo = new PDO($dsn, $dbUser, $dbPass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);

    $sql = 'INSERT INTO formular_daten
            (vorname, nachname, firma, email, phone, anliegen, geraete, formate, kommentare)
            VALUES
            (:vorname, :nachname, :firma, :email, :phone, :anliegen, :geraete, :formate, :kommentare)';

    $stmt = $pdo->prepare($sql);
    $stmt->execute([
        ':vorname' => $vorname,
        ':nachname' => $nachname,
        ':firma' => $firmaVal,
        ':email' => $email,
        ':phone' => $phoneVal,
        ':anliegen' => $anliegen,
        ':geraete' => $geraeteText,
        ':formate' => $formateText,
        ':kommentare' => $kommentareVal,
    ]);
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode([
        'ok' => false,
        'message' => 'Fehler beim Speichern in der Datenbank.'
    ]);
    exit;
}

// Push-Benachrichtigung über ntfy.sh per PHP-cURL (nach erfolgreichem Speichern in MariaDB)
if ($ntfyTopic !== '' && $ntfyTopic !== 'ulabtool-kontakt-bitte-aendern') {
    try {
        $pushLines = [
            "Art: {$anliegen}",
            "Name: {$vorname} {$nachname}",
            "Firma: " . ($firmaVal ?? '-'),
            "E-Mail: {$email}",
            "Tel: " . ($phoneVal ?? '-'),
            "Geräte: " . ($geraeteText ?? '-'),
            "Formate: " . ($formateText ?? '-'),
        ];
        if ($kommentareVal !== null) {
            $pushLines[] = "Kommentar: {$kommentareVal}";
        }

        $safeTopic = rawurlencode($ntfyTopic);
        $ch = curl_init("https://ntfy.sh/{$safeTopic}");
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => implode("\n", $pushLines),
            CURLOPT_HTTPHEADER => [
                "Title: uLabTool ({$anliegen})",
                'Content-Type: text/plain; charset=utf-8',
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 5,
        ]);
        curl_exec($ch);
        curl_close($ch);
    } catch (Throwable $pushError) {
        // Push-Fehler blockieren die erfolgreiche DB-Speicherung nicht.
    }
}

ob_clean();
echo json_encode([
    'ok' => true,
    'message' => 'Vielen Dank! Ihre Angaben wurden in der Datenbank gespeichert.'
]);
