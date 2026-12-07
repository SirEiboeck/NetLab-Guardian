<?php
declare(strict_types=1);

/** Deployment policy shared by HTTP, worker and scheduled mail (not user-editable). */
function netlabSecurityPolicy(): array
{
    static $policy = null;
    if ($policy !== null) return $policy;
    $defaults = [
        'require_https' => false,
        'allowed_networks' => ['10.78.1.0/24', '10.78.2.0/24', '10.78.3.0/24'],
    ];
    $path = dirname(__DIR__, 2) . '/security.local.php';
    if ((file_exists($path) || is_link($path)) && (!is_file($path) || is_link($path) || !is_readable($path))) {
        throw new RuntimeException('Lokale Sicherheitskonfiguration nicht lesbar oder keine reguläre Datei.');
    }
    $local = is_file($path) ? require $path : [];
    if (!is_array($local) || array_diff_key($local, $defaults)) {
        throw new RuntimeException('Ungültige lokale Sicherheitskonfiguration.');
    }
    $candidate = array_replace($defaults, $local);
    if (!is_bool($candidate['require_https']) || !is_array($candidate['allowed_networks']) ||
        !$candidate['allowed_networks'] || !array_is_list($candidate['allowed_networks'])) {
        throw new RuntimeException('Ungültige lokale Sicherheitskonfiguration.');
    }
    foreach ($candidate['allowed_networks'] as $cidr) netlabParseCidr($cidr);
    return $policy = $candidate;
}

function netlabParseCidr(mixed $cidr): array
{
    if (!is_string($cidr) || !preg_match('~^([^/]+)/([0-9]{1,3})$~D', $cidr, $m) ||
        !filter_var($m[1], FILTER_VALIDATE_IP)) {
        throw new RuntimeException('Ungültiger CIDR-Eintrag in der Sicherheitskonfiguration.');
    }
    $network = inet_pton($m[1]);
    $bits = (int) $m[2];
    if ($bits < 1 || $bits > strlen($network) * 8) {
        throw new RuntimeException('Ungültige CIDR-Präfixlänge in der Sicherheitskonfiguration.');
    }
    return [$network, $bits];
}

function netlabIpAllowed(string $ip): bool
{
    if (!filter_var($ip, FILTER_VALIDATE_IP)) return false;
    $address = inet_pton($ip);
    // Keine IPv4-mapped IPv6-Adressen: einheitliche Prüfung ohne Adressalias.
    if (strlen($address) === 16 && substr($address, 0, 12) === str_repeat("\0", 10) . "\xff\xff") return false;
    foreach (netlabSecurityPolicy()['allowed_networks'] as $cidr) {
        [$network, $bits] = netlabParseCidr($cidr);
        if (strlen($network) !== strlen($address)) continue;
        $bytes = intdiv($bits, 8);
        $rest = $bits % 8;
        if (substr($network, 0, $bytes) !== substr($address, 0, $bytes)) continue;
        if ($rest && ((ord($network[$bytes]) ^ ord($address[$bytes])) & (0xff << (8 - $rest)))) continue;
        return true;
    }
    return false;
}

function netlabRequireAllowedIp(string $ip): void
{
    if (!netlabIpAllowed($ip)) {
        throw new RuntimeException('Prüfziel liegt außerhalb der freigegebenen Labornetze: ' . $ip);
    }
}

function netlabIsHttps(): bool
{
    // Forwarded-Header sind nicht vertrauenswürdig. Ein TLS-Proxy muss HTTPS
    // ausschließlich serverseitig setzen (siehe SECURITY_UPDATE.md).
    return in_array(strtolower((string) ($_SERVER['HTTPS'] ?? '')), ['on', '1'], true);
}

function netlabSessionFingerprint(string $passwordHash): string
{
    return hash('sha256', $passwordHash);
}

/** A background status request must not keep an abandoned browser logged in. */
function netlabSessionValid(array $session, ?array $account, int $now): bool
{
    return $account !== null && isset($session['user'], $session['role'], $session['auth_at'], $session['last_activity'], $session['auth_fingerprint']) &&
        is_int($session['auth_at']) && is_int($session['last_activity']) &&
        $session['auth_at'] <= $session['last_activity'] && $session['last_activity'] <= $now &&
        $now - $session['last_activity'] < 1800 && $now - $session['auth_at'] < 43200 &&
        $session['user'] === $account['username'] && $session['role'] === $account['role'] &&
        in_array($account['role'], ['admin', 'viewer'], true) && is_string($session['auth_fingerprint']) &&
        hash_equals(netlabSessionFingerprint($account['password_hash']), $session['auth_fingerprint']);
}

function netlabBackgroundRequest(): bool
{
    return ($_SERVER['REQUEST_METHOD'] ?? '') === 'GET' && (
        in_array(basename((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')), ['scan_status.php', 'device_command_log.php'], true) ||
        ($_SERVER['HTTP_X_NETLAB_BACKGROUND'] ?? '') === '1');
}
