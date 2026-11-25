<?php
declare(strict_types=1);

function h(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}
function csrf(): string
{
    if (!isset($_SESSION['csrf']))
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}
function checkCsrf(): void
{
    if (!hash_equals(csrf(), (string) ($_POST['csrf'] ?? ''))) {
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
        if (isAjaxFormPost()) {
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
function rackLabel(int $rack): string
{
    return '10.78.' . $rack . '.x';
}
function statusFor(int $deviceId, array $openIssues, ?string $lastChecked): string
{
    $level = 'unknown';
    foreach ($openIssues as $issue) {
        if ((int) $issue['device_id'] !== $deviceId)
            continue;
        // Rein informative Professor-Notizen sind keine Übungsblocker.
        if (in_array(trim((string) $issue['type']), ['Info', 'Hinweis'], true)) continue;
        if (preg_match('/critical|kritisch|offline|down|ausfall|nicht erreichbar|error/i', (string) $issue['type']))
            return 'critical';
        $level = 'warning';
    }
    return $level === 'unknown' && $lastChecked !== null ? 'checked' : $level;
}
function statusLabel(string $status): string
{
    return ['critical' => 'Eingriff erforderlich', 'warning' => 'Eingriff erforderlich',
        'checked' => 'Einsatzbereit', 'unknown' => 'Nicht ausreichend geprüft'][$status] ?? 'Nicht ausreichend geprüft';
}
function pillClass(string $status): string
{
    return ['critical' => 'red-pill', 'warning' => 'red-pill', 'checked' => 'green-pill', 'unknown' => 'neutral-pill'][$status] ?? 'neutral-pill';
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
