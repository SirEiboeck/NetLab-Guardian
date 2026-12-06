<?php
declare(strict_types=1);
require_once __DIR__ . '/../app/Support/helpers.php';
function expectAssessment(array $device, array $issues, array $expected): void {
    $actual = deviceAssessment($device, $issues);
    if ($actual !== $expected) throw new RuntimeException(json_encode([$actual, $expected]));
}
$device = ['id' => 1, 'last_command_log' => '[{"command":"show version","status":"success"}]'];
$issue = static fn(string $command, string $code): array => ['device_id' => 1, 'type' => 'Python-Check: Befund', 'source_key' => 'python|' . rawurlencode($command) . '|' . $code];
$hw = $issue('show env all', 'environment_health.abc');
$login = $issue('_transport', 'authentication_failed');
$unreachable = $issue('_transport', 'unreachable');
$enable = $issue('_transport', 'enable_secret_rejected');
$system = $issue('show boot', 'boot_failure.abc');
expectAssessment($device, [], ['status'=>'checked','can_config'=>true,'hardware_problem'=>false]);
expectAssessment($device, [$hw], ['status'=>'warning','can_config'=>true,'hardware_problem'=>true]);
expectAssessment($device, [$hw,$login], ['status'=>'credentials','can_config'=>false,'hardware_problem'=>true]);
expectAssessment($device, [$enable], ['status'=>'credentials','can_config'=>false,'hardware_problem'=>false]);
expectAssessment($device, [$unreachable], ['status'=>'unreachable','can_config'=>false,'hardware_problem'=>false]);
expectAssessment($device, [$system], ['status'=>'critical','can_config'=>false,'hardware_problem'=>false]);
$partial = $device + ['last_checked_at' => null];
expectAssessment($partial, [], ['status'=>'unknown','can_config'=>false,'hardware_problem'=>false]);
$device['last_command_log'] = '[{"command":"Verbindung / Anmeldung","status":"failed"}]';
expectAssessment($device, [$hw], ['status'=>'warning','can_config'=>false,'hardware_problem'=>true]);
expectAssessment($device, [], ['status'=>'unknown','can_config'=>false,'hardware_problem'=>false]);
$device['last_command_log'] = null;
expectAssessment($device, [], ['status'=>'unknown','can_config'=>false,'hardware_problem'=>false]);
$device['last_command_log'] = '[{"command":"show version","status":"failed"},{"command":"show version | include Software","status":"success"}]';
expectAssessment($device, [$hw], ['status'=>'warning','can_config'=>true,'hardware_problem'=>true]);
expectAssessment($device, [$hw,$system], ['status'=>'critical','can_config'=>false,'hardware_problem'=>true]);
$device['last_command_log'] = '[{"command":"show version | include uptime","status":"success"}]';
expectAssessment($device, [], ['status'=>'checked','can_config'=>true,'hardware_problem'=>false]);
// Vollständiges Dashboard mit überlappenden Befunden rendern.
$devices = [array_merge($device, deviceAssessment($device, [$hw,$system]), ['rack'=>null,'unit'=>null]),
    array_merge($device, deviceAssessment($device, [$hw]), ['rack'=>null,'unit'=>null,'id'=>2])];
$statuses = array_count_values(array_column($devices, 'status'));
$statusCount = static fn(string $status): int => $statuses[$status] ?? 0;
$incidentCounts = ['all'=>3,'open'=>3,'resolved'=>0];
$filter = 'issues'; $problemRacks = [];
$_SESSION = ['user'=>'Test','role'=>'viewer'];
ob_start(); require __DIR__ . '/../app/Views/dashboard.php'; $html = ob_get_clean();
if (!str_contains($html, 'aria-label="Hardwareproblem: 2 (100,0 %)"') ||
    !str_contains($html, 'device_status=hardware#inventory') ||
    !str_contains($html, 'aria-label="Nur Hardwareproblem: 1 (50,0 %)"')) {
    throw new RuntimeException('Dashboard zählt überlappende Hardwarebefunde nicht korrekt');
}
echo "PHP Gerätegruppen: 13 Fälle und Dashboard OK\n";
