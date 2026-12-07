<?php
declare(strict_types=1);

if (loggedIn()) redirect('index.php');
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    checkCsrf();
    $username = is_string($_POST['username'] ?? null) ? trim($_POST['username']) : '';
    $password = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
    $address = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    $validName = preg_match('/^[a-zA-Z0-9_.-]{3,40}$/D', $username) === 1;
    $validPassword = strlen($password) <= 1024 && !str_contains($password, "\0");
    try {
        $limiter = $db->loginRateLimit();
        $retry = $limiter->reserve($address, $validName ? $username : '[invalid]', time());
        if ($retry > 0) {
            http_response_code(429);
            header('Retry-After: ' . $retry);
            $error = 'Zu viele Anmeldeversuche. Bitte später erneut versuchen.';
        } else {
            $user = $validName ? $db->siteUser($username) : null;
            // Auch bei unbekannten Konten tatsächlich eine Passwortprüfung ausführen.
            $hash = $user['password_hash'] ?? '$2y$12$VwF/f9t/32LWk4C8Hb6hdOu/lrQwqIz8Kd5e4t2l3jCTZLAGPngNC';
            $matches = password_verify($validPassword ? $password : '', $hash);
            if ($user && $validPassword && $matches) {
                $limiter->success($address, $username);
                if (!session_regenerate_id(true)) throw new RuntimeException('Session-ID konnte nicht erneuert werden.');
                $now = time();
                $_SESSION = [
                    'user' => $user['username'], 'role' => $user['role'],
                    'auth_at' => $now, 'last_activity' => $now,
                    'auth_fingerprint' => netlabSessionFingerprint($user['password_hash']),
                    'csrf' => bin2hex(random_bytes(32)),
                ];
                redirect('index.php');
            }
            $error = 'Benutzername oder Passwort ist falsch.';
        }
    } catch (Throwable $e) {
        error_log('[NetLab Guardian] Login nicht verfügbar: ' . get_class($e));
        http_response_code(503);
        $error = 'Anmeldung derzeit nicht verfügbar. Bitte später erneut versuchen.';
    }
}
