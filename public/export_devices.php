<?php
declare(strict_types=1);

require __DIR__ . '/../bootstrap.php';
requireLogin();
require __DIR__ . '/../app/Support/DeviceCsv.php';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    header('Allow: GET');
    http_response_code(405);
    exit;
}
$id = array_key_exists('id', $_GET) ? positiveId($_GET['id']) : null;
if ($id !== null) {
    $device = $id > 0 ? $db->get('device', $id) : null;
    if (!$device) { http_response_code(404); exit('Gerät nicht gefunden.'); }
    $devices = [$device];
} else {
    // Same active inventory scope as the overview, regardless of UI filters.
    $devices = $db->all('device', ['removed_at' => null], 10000);
    usort($devices, 'rackCompareDevices');
}
$issues = $db->openIssues();
$filename = ($id === null ? 'netlab-geraete' : 'netlab-geraet-' . $id) . '-' . gmdate('Y-m-d') . '.csv';
header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
$out = fopen('php://output', 'wb');
writeDeviceCsv($out, $devices, $issues);
fclose($out);
