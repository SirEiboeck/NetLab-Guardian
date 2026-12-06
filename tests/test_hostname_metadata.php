<?php
declare(strict_types=1);
// Alte und manuell vorerfasste Hostnamen werden nach bestätigtem Scan aktualisiert.
require_once __DIR__ . '/../app/Database/db_internal_api.php';
require_once __DIR__ . '/../app/Checks/IncidentResults.php';
$view = file_get_contents(__DIR__ . '/../app/Views/pages/device.php');
if (!is_string($view) || !str_contains($view, 'Keine Login-Zugangsdaten gespeichert')
    || !str_contains($view, 'Zugangsdaten sind nur für Administratoren sichtbar')) {
    throw new RuntimeException('Anzeigestatus für fehlende bzw. geschützte Zugangsdaten fehlt');
}
if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    echo "PHP-Hostname-Regression: Anzeige OK, DB-Test übersprungen (PDO_SQLite fehlt)\n";
    exit(0);
}
$file = tempnam(sys_get_temp_dir(), 'netkab-host-');
if ($file === false) throw new RuntimeException('Keine temporäre DB möglich');
unlink($file);
try {
    $db = new DBInternalAPI($file);
    $id = (int) $db->insert('device', [
        'hostname' => 'AlterEintrag',
        'device_type' => 'Switch',
        'management_ip' => '10.78.1.3',
    ]);
    $device = $db->get('device', $id);
    rackSaveDiscoveredMetadata($db, $id, $device, [
        'hostname' => 'Switch',
        'uptime' => '6 hours, 31 minutes',
        'software_image' => 'flash:/c2960x.bin',
    ], []);
    $after = $db->get('device', $id);
    if ($after['hostname'] !== 'Switch' || $after['discovered_hostname'] !== 'Switch'
        || $after['uptime'] !== '6 hours, 31 minutes'
        || $after['software_image'] !== 'flash:/c2960x.bin') {
        throw new RuntimeException('Hostname oder CLI-Metadaten nicht gespeichert');
    }
    rackSaveDiscoveredMetadata($db, $id, $after, ['firmware' => '15.2(2)E4'], []);
    $after = $db->get('device', $id);
    if ($after['hostname'] !== 'Switch') {
        throw new RuntimeException('Hostname ohne neue Belege darf nicht gelöscht werden');
    }
    echo "PHP-Hostname-Regression: OK\n";
} finally {
    @unlink($file);
}
