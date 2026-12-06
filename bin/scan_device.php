<?php
declare(strict_types=1);

/** Isolierter Geräteprozess: Argument ist nur die Task-ID, keine Credentials. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/../app/Checks/bootstrap.php';
require __DIR__ . '/../app/Queue/ScanQueue.php';
require __DIR__ . '/../app/Queue/ScanDeviceTask.php';

$id = filter_var($argv[1] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($id === false) { fwrite(STDERR, "Fehlende/ungültige Scan-Task-ID.\n"); exit(2); }
$queue = new ScanQueue();
$task = $queue->claimedTask((int) $id);
if ($task === null) { exit(0); } // z.B. abgebrochener Auftrag
try {
    $config = $queue->readConfig((int) $task['job_id']);
    [$state, $message, $registered] = scanDeviceTask($queue, $db, $task, $config);
} catch (Throwable $error) {
    // KEINE Exception-Nachricht oder Tracebacks: sie könnten Credentials enthalten.
    error_log('[NetLab Scan] Aufgabe ' . $id . ' fehlgeschlagen: ' . get_class($error));
    $state = 'error';
    $message = 'Interner Gerätefehler. journalctl -u netlab-scan-worker.service prüfen.';
    $registered = false;
    if ($queue->isTaskRunning((int) $id)) {
        try {
            recordScanFailure($db, (string) $task['ip'], 'scan_execution_error', 'Interner Prüffehler',
                'Die Scan-Ausführung konnte nicht abgeschlossen werden. Kein bestätigter Geräte- oder Hardwaredefekt.');
        } catch (Throwable $saveError) {
            error_log('[NetLab Scan] Prüffehler konnte nicht gespeichert werden: ' . get_class($saveError));
        }
    }
}
try {
    $queue->finish($task, $state, $message, $registered);
} catch (Throwable $error) {
    error_log('[NetLab Scan] Task ' . $id . ' konnte nicht abgeschlossen werden: ' . get_class($error));
    exit(1);
}
exit(0);
