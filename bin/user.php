<?php
declare(strict_types=1);

// CLI-only: Benutzeranlage und Passwortänderung; niemals über den Browser.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/db_internal_api.php';

$username = trim((string) ($argv[1] ?? ''));
$role = (string) ($argv[2] ?? 'admin');
if ($username === '' || !preg_match('/^[a-zA-Z0-9_.-]{3,40}$/', $username) || !in_array($role, ['admin', 'viewer'], true)) {
    fwrite(STDERR, "Aufruf: php bin/user.php BENUTZERNAME [admin|viewer]\n");
    exit(1);
}

if (function_exists('stream_isatty') && !stream_isatty(STDIN)) {
    fwrite(STDERR, "Passwort nur interaktiv über ein Terminal eingeben (nicht als Parameter).\n");
    exit(1);
}

// Beide Eingaben werden versteckt erfasst; bei einem Fehler wird noch nichts gespeichert.
function readPasswordFromTerminal(string $prompt): string|false
{
    echo $prompt;
    $hideInput = DIRECTORY_SEPARATOR === '/' && function_exists('shell_exec')
        && function_exists('stream_isatty') && stream_isatty(STDIN);
    if ($hideInput) {
        @shell_exec('stty -echo 2>/dev/null');
    }
    try {
        $value = fgets(STDIN);
    } finally {
        if ($hideInput) {
            @shell_exec('stty echo 2>/dev/null');
        }
        echo "\n";
    }
    return $value === false ? false : rtrim($value, "\r\n");
}

while (true) {
    $password = readPasswordFromTerminal("Neues Passwort für {$username} ({$role}): ");
    if ($password === false) {
        fwrite(STDERR, "Passwort-Eingabe abgebrochen.\n");
        exit(1);
    }
    if (strlen($password) < 8 || strlen($password) > 72 || str_contains($password, "\0")) {
        fwrite(STDERR, "Passwort muss 8 bis 72 Byte lang sein und darf kein Nullbyte enthalten. Bitte erneut eingeben.\n");
        continue;
    }
    $confirmation = readPasswordFromTerminal('Passwort wiederholen: ');
    if ($confirmation === false) {
        fwrite(STDERR, "Passwort-Bestätigung abgebrochen.\n");
        exit(1);
    }
    if (!hash_equals($password, $confirmation)) {
        fwrite(STDERR, "Passwörter stimmen nicht überein. Bitte beide erneut eingeben.\n");
        $password = '';
        $confirmation = '';
        continue;
    }
    $confirmation = '';
    break;
}
try {
    $db = new DBInternalAPI();
    $db->setSiteUser($username, password_hash($password, PASSWORD_DEFAULT), $role);
    echo "Benutzer wurde angelegt/aktualisiert.\n";
} catch (PDOException $error) {
    fwrite(STDERR, "Datenbankfehler: " . $error->getMessage() . "\n"
        . "Prüfe storage/inventory.sqlite und Rechte oder führe sudo ./install.sh aus.\n");
    exit(1);
}
