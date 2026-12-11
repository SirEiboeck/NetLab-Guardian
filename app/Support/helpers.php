<?php
declare(strict_types=1);
require_once __DIR__ . '/DeviceEndpoint.php';

function h(mixed $value): string
{
    return htmlspecialchars(is_scalar($value) ? (string) $value : '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function csrf(): string
{
    if (!isset($_SESSION['csrf']))
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}
function checkCsrf(): void
{
    if (!is_string($_POST['csrf'] ?? null) || !hash_equals(csrf(), $_POST['csrf'])) {
        http_response_code(403);
        exit('Ungültige Anfrage (CSRF).');
    }
}
function loggedIn(): bool
{
    return isset($_SESSION['user'], $_SESSION['role']) && in_array($_SESSION['role'], ['admin', 'viewer'], true);
}
function isAdmin(): bool
{
    return loggedIn() && $_SESSION['role'] === 'admin';
}
function isAjaxFormPost(): bool
{
    // Der FormData-Marker funktioniert auch, wenn ein Reverse-Proxy die
    // X-Requested-With-Header nicht an PHP-FPM weiterreicht.
    return (string) ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
        && ((string) ($_POST['_netlab_ajax'] ?? '') === '1'
            || strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest');
}
function requireLogin(): void
{
    if (!loggedIn()) {
        if (isAjaxFormPost() || netlabBackgroundRequest()) {
            header('X-NetLab-Redirect: login.php');
            http_response_code(401);
            exit;
        }
        header('Location: login.php', true, 303);
        exit;
    }
}
function requireAdmin(): void
{
    requireLogin();
    if (!isAdmin()) {
        http_response_code(403);
        exit('Zugriff nur für Administratoren.');
    }
}
function redirect(string $destination): never
{
    // AJAX-POSTs dürfen dem Redirect nicht automatisch folgen: Ein durch
    // Reverse-Proxy/DirectoryIndex abweichender Pfad (z.B. / statt /index.php)
    // würde sonst einen 404 auslösen, obwohl der POST bereits gespeichert wurde.
    // Das Ziel wird deshalb als Header übergeben. Ohne JavaScript bleibt
    // Post/Redirect/Get (HTTP 303) unverändert erhalten.
    if (isAjaxFormPost()) {
        header('X-NetLab-Redirect: ' . $destination);
        http_response_code(204);
        exit;
    }
    header('Location: ' . $destination, true, 303);
    exit;
}
function flash(string $message): void
{
    $_SESSION['flash'] = $message;
}
function takeFlash(): string
{
    $message = (string) ($_SESSION['flash'] ?? '');
    unset($_SESSION['flash']);
    return $message;
}
function positiveId(mixed $value): int
{
    $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    return $id === false ? 0 : $id;
}
function rackAndUnit(?string $position): array
{
    if (preg_match('/^Rack ([1-3]) \/ HE ([1-9]|[12][0-9]|30)$/', trim((string) $position), $m)) {
        return [(int) $m[1], (int) $m[2]];
    }
    return [null, null];
}
/** Rack-only location; old HE values remain readable without asserting a physical position. */
function rackNumber(?string $position): ?int
{
    if (preg_match('/^Rack ([1-3])(?: \/ (?:HE (?:[1-9]|[12][0-9]|30)|Ohne HE))?$/D', trim((string) $position), $match)) {
        return (int) $match[1];
    }
    return null;
}
function rackDisplayName(?string $position): string
{
    $rack = rackNumber($position);
    return $rack === null ? '' : "Rack $rack";
}
function rackLabel(int $rack): string
{
    return '10.78.' . $rack . '.x';
}
/** Gerätezustand und bestätigter CLI-Zugang sind zwei getrennte Merkmale. */
function deviceAssessment(array $device, array $openIssues, bool $includeRackFlags = false): array
{
    $log = json_decode((string) ($device['last_command_log'] ?? ''), true);
    $cli = false;
    foreach (is_array($log) ? $log : [] as $entry) {
        if (in_array($entry['command'] ?? '', ['show version', 'show version | include Software', 'show version | include uptime'], true) &&
            in_array($entry['status'] ?? '', ['success', 'findings'], true)) $cli = true;
    }
    // Alte Teil-Commits (Protokoll vorhanden, Check nie abgeschlossen) nicht freigeben.
    if (array_key_exists('last_checked_at', $device) && (empty($device['last_checked_at']) ||
        (string) ($device['last_command_log_at'] ?? '') > (string) $device['last_checked_at'])) $cli = false;
    $hardware = false;
    $other = false;
    $credentials = false;
    $unreachable = false;
    foreach ($openIssues as $issue) {
        if ((int) $issue['device_id'] !== (int) $device['id']) continue;
        if (in_array(trim((string) $issue['type']), ['Info', 'Hinweis'], true)) continue;
        $parts = explode('|', (string) ($issue['source_key'] ?? ''), 3);
        $code = $parts[0] === 'python' ? explode('.', rawurldecode($parts[2] ?? ''), 2)[0] : '';
        if (in_array($code, ['authentication_failed', 'enable_secret_rejected'], true)) {
            $credentials = true;
        } elseif ($code === 'unreachable') {
            $unreachable = true;
        } elseif (in_array($code, ['environment_health', 'inventory_fault'], true)) {
            $hardware = true;
        } else {
            // Boot-, Prozess-, Transport- und manuelle Befunde nicht pauschal freigeben.
            $other = true;
        }
    }
    $status = match (true) {
        $unreachable => 'unreachable',
        $credentials => 'credentials',
        $other => 'critical',
        $hardware => 'warning',
        $cli => 'checked',
        default => 'unknown',
    };
    $assessment = ['status' => $status, 'can_config' => $cli && !$unreachable && !$credentials && !$other,
        'hardware_problem' => $hardware];
    if ($includeRackFlags) {
        $assessment['rack_flags'] = array_keys(array_filter([
            'unreachable' => $unreachable, 'credentials' => $credentials, 'critical' => $other,
            'hardware' => $hardware, 'unknown' => $status === 'unknown', 'checked' => $status === 'checked',
        ]));
    }
    return $assessment;
}
function statusLabel(string $status): string
{
    return ['critical' => 'Prüfung / Systemproblem', 'warning' => 'Hardwareproblem',
        'credentials' => 'Zugangsdaten unbekannt / Enable fehlt', 'unreachable' => 'Nicht erreichbar',
        'checked' => 'Ohne bekannte Befunde', 'unknown' => 'Nicht ausreichend geprüft'][$status] ?? 'Nicht ausreichend geprüft';
}
function pillClass(string $status): string
{
    return ['critical' => 'red-pill', 'warning' => 'amber-pill', 'credentials' => 'credentials-pill',
        'unreachable' => 'red-pill', 'checked' => 'green-pill', 'unknown' => 'neutral-pill'][$status] ?? 'neutral-pill';
}
function issueCritical(array $issue): bool
{
    return (bool) preg_match('/critical|kritisch|offline|down|ausfall|nicht erreichbar|error/i', (string) $issue['type']);
}

/**
 * Zulässiges Ziel des „← Geräte“-Links. Keine fremden URLs oder lokalen
 * Unterpfade erlauben, damit der Rückweg auch nach POST/Redirect sicher bleibt.
 */
function deviceReturnTarget(mixed $candidate): string
{
    $default = 'details.php#inventory';
    if (!is_string($candidate) || $candidate === '' || strlen($candidate) > 700 ||
        preg_match('/[\x00-\x1f\x7f]/', $candidate)) {
        return $default;
    }
    $parts = parse_url($candidate);
    if ($parts === false || isset($parts['scheme'], $parts['host']) ||
        isset($parts['scheme']) || isset($parts['host']) || isset($parts['user']) ||
        isset($parts['pass']) || isset($parts['port'])) {
        return $default;
    }
    $path = $parts['path'] ?? '';
    if (!in_array($path, ['index.php', 'details.php'], true)) return $default;
    parse_str((string) ($parts['query'] ?? ''), $query);
    $params = [];
    if ($path === 'index.php') {
        if (($query['filter'] ?? '') === 'issues') $params['filter'] = 'issues';
        $anchor = (string) ($parts['fragment'] ?? 'racks');
        if (!preg_match('/^(?:overview|racks|rack-[123])$/', $anchor)) $anchor = 'racks';
    } else {
        if (isset($query['q']) && is_string($query['q']) && strlen($query['q']) <= 160) {
            $params['q'] = $query['q'];
        }
        if (in_array($query['device_status'] ?? null, ['checked', 'warning', 'critical', 'credentials', 'unreachable', 'unknown', 'can_config', 'hardware'], true)) {
            $params['device_status'] = $query['device_status'];
        }
        if (in_array($query['incidents'] ?? null, ['open', 'resolved', 'all'], true)) {
            $params['incidents'] = $query['incidents'];
        }
        $anchor = ($parts['fragment'] ?? '') === 'issues' ? 'issues' : 'inventory';
    }
    return $path . ($params ? '?' . http_build_query($params) : '') . '#' . $anchor;
}

/** Liefert den Gerätelink mit einem ausdrücklich validierten Rücksprungziel. */
function deviceLink(int $id, string $backTarget, string $fragment = ''): string
{
    return 'device.php?id=' . $id . '&back=' . rawurlencode(deviceReturnTarget($backTarget)) . $fragment;
}
