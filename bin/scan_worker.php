<?php
declare(strict_types=1);

/**
 * Persistenter Supervisor für parallele, isolierte Geräteprüfungen.
 * Eine globale Sperre schützt vor dem täglichen systemd-Check; innerhalb
 * dieses Workers dürfen mehrere Geräte gleichzeitig geprüft werden.
 * Scan-Jobs/Ergebnisse liegen in SQLite und überleben Seitenwechsel/Neustarts.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../bootstrap.php';
require __DIR__ . '/../app/Checks/bootstrap.php';
require __DIR__ . '/../app/Queue/ScanQueue.php';
require __DIR__ . '/../app/Queue/ScanDeviceTask.php';

$handle = @fopen(ProjectPaths::storage() . '/scan_worker.lock', 'c');
if (!is_resource($handle) || !flock($handle, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "NetLab: Scan-Worker läuft bereits oder Sperrdatei nicht zugänglich.\n");
    exit(1);
}
$queue = new ScanQueue();
$queue->recoverInterrupted();

// Jeder Slot ist EIN isoliertes PHP/Python-Prozesspaar, kein verschachtelter
// 20er-Threadpool. Auf Raspberry Pi 4/5 sechs Slots als Startwert;
// über NETLAB_SCAN_CONCURRENCY 1..20 konfigurierbar (20 nur nach Messung).
$configured = filter_var(getenv('NETLAB_SCAN_CONCURRENCY') ?: '6', FILTER_VALIDATE_INT);
$capacity = max(1, min(20, ($configured === false ? 6 : $configured)));
$queue->poolSize($capacity);
error_log('[NetLab Scan] Supervisor gestartet; parallele Geräteprüfungen: ' . $capacity);

/** @var array<int,array{process:resource,task:array,stderr:resource}> $children */
$children = [];
$deviceLock = null;

/** Startet nur fest hinterlegtes PHP-CLI-Skript und Task-ID, niemals Secrets. */
function startScanTask(array $task): array
{
    $process = @proc_open([PHP_BINARY, __DIR__ . '/scan_device.php', (string) (int) $task['id']], [
        0 => ['file', '/dev/null', 'r'],
        1 => ['file', '/dev/null', 'w'],
        2 => ['pipe', 'w'],
    ], $pipes, dirname(__DIR__), null, ['bypass_shell' => true]);
    if (!is_resource($process)) throw new RuntimeException('Geräteprozess konnte nicht gestartet werden.');
    stream_set_blocking($pipes[2], false);
    return [$process, $pipes[2]];
}

while (true) {
    try {
        $queue->heartbeat();
        // Alle laufenden Kinder beobachten; jeder Child persistiert seinen
        // Status selbst. Bei abnormalem Exit wird ein hängender Task beendet.
        foreach ($children as $id => $child) {
            // STDERR laufend entleeren, damit kein Prozess an vollem Pipe-Puffer
            // hängen bleibt. Rohdaten wegen möglicher Secrets NICHT protokollieren.
            @stream_get_contents($child['stderr']);
            $status = proc_get_status($child['process']);
            if ($status['running']) continue;
            $exitCode = $status['exitcode'];
            @stream_get_contents($child['stderr']);
            fclose($child['stderr']);
            proc_close($child['process']);
            unset($children[$id]);
            if ($queue->isTaskRunning($id)) {
                try {
                    recordScanFailure($db, (string) $child['task']['ip'], 'scan_execution_error', 'Geräteprozess abgebrochen',
                        'Der Prüfprozess wurde unerwartet beendet. Kein bestätigter Hardwaredefekt.');
                } catch (Throwable $error) {
                    error_log('[NetLab Scan] Prüffehler konnte nicht gespeichert werden: ' . get_class($error));
                }
                $queue->finish($child['task'], 'error',
                    'Geräteprozess wurde unerwartet beendet (Exit-Code ' . $exitCode . ').');
            }
        }

        // Beim letzten Kind die Gerätesperre wieder freigeben; niemals
        // sperren, während die Queue leer ist.
        if (!$children && is_resource($deviceLock)) {
            flock($deviceLock, LOCK_UN);
            fclose($deviceLock);
            $deviceLock = null;
        }

        if (count($children) < $capacity) {
            if (!is_resource($deviceLock)) {
                try {
                    $deviceLock = RackCheckLock::acquire();
                } catch (RuntimeException $error) {
                    // Tagescheck aktiv: Aufträge bleiben unverändert in Queue.
                    if (!str_contains($error->getMessage(), 'läuft tatsächlich bereits')) {
                        error_log('[NetLab Scan] Globale Sperre nicht verfügbar: ' . get_class($error));
                    }
                }
            }
            if (is_resource($deviceLock)) {
                while (count($children) < $capacity) {
                    $task = $queue->claim();
                    if ($task === null) break;
                    try {
                        [$process, $stderr] = startScanTask($task);
                        $children[(int) $task['id']] = [
                            'process' => $process,
                            'stderr' => $stderr,
                            'task' => $task,
                        ];
                    } catch (Throwable $error) {
                        error_log('[NetLab Scan] Kindprozessstart fehlgeschlagen: ' . get_class($error));
                        $queue->finish($task, 'error', 'Geräteprozess konnte nicht gestartet werden.');
                    }
                }
                if (!$children) {
                    flock($deviceLock, LOCK_UN);
                    fclose($deviceLock);
                    $deviceLock = null;
                }
            }
        }
        usleep($children ? 300_000 : 800_000);
    } catch (Throwable $error) {
        error_log('[NetLab Scan] Supervisorfehler: ' . get_class($error));
        // Keine globale Rücksetzung, solange Kinder noch laufen.
        // recoverInterrupted() nur bei exklusivem Worker-Neustart.
        sleep(2);
    }
}
