<?php
declare(strict_types=1);
require_once __DIR__ . '/../app/Database/db_internal_api.php';
require_once __DIR__ . '/../app/Support/helpers.php';
require_once __DIR__ . '/../app/Checks/IncidentResults.php';
require_once __DIR__ . '/../app/Queue/ScanDeviceTask.php';
if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    echo "PHP Scan-Persistenz: übersprungen (PDO_SQLite fehlt)\n";
    exit(0);
}
function verifyScan(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
$file = tempnam(sys_get_temp_dir(), 'netlab-scan-');
if ($file === false) throw new RuntimeException('Keine temporäre DB möglich');
unlink($file);
try {
    $db = new DBInternalAPI($file);
    $ip = '192.0.2.12';
    $deviceId = (int) $db->insert('device', [
        'hostname' => 'Vorläufig', 'device_type' => 'Unbekannt', 'management_ip' => $ip,
        'rack_position' => 'Rack 2 / HE 12', 'notes' => 'IP-Scan: TCP-Port erreichbar. Anmeldung/CLI noch nicht bestätigt;',
    ]);
    $plan = ['ip' => $ip, 'credentials' => []];
    $result = ['status' => 'ok', 'cli_accessible' => true, 'authenticated' => false,
        'authentication_method' => 'no_login', 'issues' => [], 'evaluated_commands' => ['show version'],
        'command_results' => [['command' => 'show version', 'status' => 'success', 'detail' => 'OK']]];
    $save = static function (array $result) use ($db, $plan, $ip): void {
        saveRackCheckResults($db, $db->activeDevices(), [$plan], [], [$ip => $result], 2, []);
    };
    $save($result);
    $device = $db->get('device', $deviceId);
    verifyScan(!empty($device['last_checked_at']) && !empty($device['last_command_log_at']), 'Prüfzeitpunkte fehlen');
    verifyScan($device['last_authentication_method'] === 'no_login', 'Offener CLI-Zugang nicht gespeichert');
    verifyScan(str_contains($device['notes'], 'CLI-Zugang bestätigt'), 'Vorläufige Notiz nicht aktualisiert');
    verifyScan(deviceAssessment($device, $db->openIssues())['can_config'], 'CLI-Zugang nicht bestätigt');
    recordScanFailure($db, $ip, 'scan_timeout', 'Zeitlimit', 'Prüfung abgebrochen.');
    $device = $db->get('device', $deviceId);
    verifyScan(deviceAssessment($device, $db->openIssues())['status'] === 'critical', 'Prüffehler nicht im Rack-Status');
    verifyScan(count($db->openIssues()) === 1 && $device['last_authentication_method'] === null, 'Prüffehler nicht gespeichert');
    $save($result);
    verifyScan(count($db->openIssues()) === 0, 'Behobener Prüffehler nicht geschlossen');
    verifyScan(deviceAssessment($db->get('device', $deviceId), $db->openIssues())['can_config'], 'CLI nach Folgescan nicht bestätigt');
    // Ein erfolgreicher kurzer Fallback schließt den alten Ausführungsfehler,
    // aber nicht einen früheren Neustartbefund, dessen Daten jetzt fehlen.
    $previous = $result;
    $previous['status'] = 'error';
    $previous['issues'] = [
        ['command'=>'show version', 'code'=>'execution_failed', 'message'=>'Timeout', 'details'=>'Timeout'],
        ['command'=>'show version', 'code'=>'reload_reason.abc', 'message'=>'Neustart', 'details'=>'Watchdog'],
    ];
    $previous['evaluated_commands'] = [];
    $save($previous);
    $fallback = $result;
    $fallback['evaluated_commands'] = [];
    $fallback['completed_commands'] = ['show version', 'show version | include Software'];
    $fallback['skipped_commands'] = ['show version'];
    $fallback['command_results'] = [
        ['command'=>'show version', 'status'=>'failed', 'detail'=>'Timeout', 'optional'=>true],
        ['command'=>'show version | include Software', 'status'=>'success', 'detail'=>'OK'],
    ];
    $fallback['metadata'] = ['software_image'=>'flash:c2801-adventerprisek9-mz.124-9.T3.bin',
        'software_feature_set'=>'Advanced Enterprise Services'];
    $save($fallback);
    $remaining = $db->openIssues();
    verifyScan(count($remaining) === 1 && str_contains($remaining[0]['source_key'], 'reload_reason'), 'Fallback löst falsche Incidents auf');
    verifyScan($db->get('device', $deviceId)['software_feature_set'] === 'Advanced Enterprise Services', 'Feature Set nicht gespeichert');
    $save($result);
    // Bei einer fehlerhaften Incident-Schreiboperation muss auch das neue Protokoll zurückrollen.
    $before = $db->get('device', $deviceId);
    $pdo = new PDO('sqlite:' . $file);
    $pdo->exec("CREATE TRIGGER reject_test_issue BEFORE INSERT ON issue BEGIN SELECT RAISE(ABORT, 'test'); END");
    $failed = false;
    try { recordScanFailure($db, $ip, 'scan_timeout', 'Zeitlimit', 'Test'); }
    catch (PDOException $error) { $failed = true; }
    verifyScan($failed && $db->get('device', $deviceId) === $before, 'Teil-Commit trotz fehlgeschlagenem Incident');
    echo "PHP Scan-Persistenz: OK\n";
} finally { @unlink($file); }
