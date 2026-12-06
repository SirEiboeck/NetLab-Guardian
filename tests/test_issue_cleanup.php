<?php
declare(strict_types=1);
// Regressionsprüfung: nur eindeutig falsche alte CPU-Prozess-Incidents schließen.
require_once __DIR__ . '/../app/Database/db_internal_api.php';
if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    echo "PHP-Regressionstest: übersprungen (PDO_SQLite nicht installiert)\n";
    exit(0);
}
$file = tempnam(sys_get_temp_dir(), 'netkab-issue-');
if ($file === false) throw new RuntimeException('Keine temporäre DB möglich');
unlink($file);  // DBInternalAPI erstellt die Tabellen nur bei einer neuen Datei.
try {
    $db = new DBInternalAPI($file);
    $pdo = new PDO('sqlite:' . $file);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec("INSERT INTO device (id, hostname, device_type) VALUES (1, 'Router', 'Router')");
    $row = $pdo->prepare("INSERT INTO issue (device_id, source_key, type, description) VALUES (1, ?, 'Python-Check: Hardwarefehler im Inventar', ?)");
    $row->execute(['python|show%20inventory|inventory_fault.0000000000000000',
        'show inventory: Unbekanntes Bauteil – 47 0 1 0 0.00% 0.00% 0.00% 0 Critical Bkgnd']);
    $row->execute(['python|show%20inventory|inventory_fault.actual',
        'show inventory: Fan Tray 1 – Status: Failed']);
    $db->syncPythonIssues(1, [], [
        'valid_response' => true, 'structured' => true,
        'evaluated' => ['show version'], 'skipped' => ['show inventory'],
        'issues' => [],
    ]);
    $rows = $pdo->query('SELECT source_key, resolved_at FROM issue ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    if ($rows[0]['resolved_at'] === null || $rows[1]['resolved_at'] !== null) {
        throw new RuntimeException('CPU-False-Positive nicht selektiv bereinigt');
    }
    echo "PHP-Regressionstest: OK\n";
} finally {
    @unlink($file);
}
