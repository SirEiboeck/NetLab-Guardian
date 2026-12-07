<?php
declare(strict_types=1);
require_once __DIR__ . '/Security.php';

/** Stable queue/result key; keep legacy port-23 keys compatible. */
function rackEndpoint(string $ip, int $port = 23): string
{
    if ($ip === '') return '';
    return $port === 23 ? $ip : (str_contains($ip, ':') ? "[$ip]:$port" : "$ip:$port");
}
function rackEndpointParts(string $endpoint): array
{
    if (filter_var($endpoint, FILTER_VALIDATE_IP)) return [$endpoint, 23];
    if (preg_match('/^(?:\[([^]]+)\]|([^:]+)):(\d+)$/D', $endpoint, $m)) {
        $ip = $m[1] !== '' ? $m[1] : $m[2];
        $port = (int) $m[3];
        if (filter_var($ip, FILTER_VALIDATE_IP) && $port >= 1 && $port <= 65535) return [$ip, $port];
    }
    throw new InvalidArgumentException('Ungültiger Geräte-Endpunkt.');
}
function rackDeviceEndpoint(array $device): string
{
    return rackEndpoint(trim((string) ($device['management_ip'] ?? '')), (int) ($device['management_port'] ?? 23));
}
function rackCompareDevices(array $a, array $b): int
{
    $pa = @inet_pton(trim((string) ($a['management_ip'] ?? '')));
    $pb = @inet_pton(trim((string) ($b['management_ip'] ?? '')));
    if ($pa === false || $pb === false) {
        $cmp = ($pa === false) <=> ($pb === false);
    } else {
        $cmp = (strlen($pa) <=> strlen($pb)) ?: strcmp($pa, $pb);
    }
    return $cmp ?: ((int) ($a['management_port'] ?? 23) <=> (int) ($b['management_port'] ?? 23))
        ?: ((int) ($a['id'] ?? 0) <=> (int) ($b['id'] ?? 0));
}
