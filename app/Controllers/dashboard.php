<?php
declare(strict_types=1);

// Rack-Aktionen sind ausschließlich auf der visuellen Startseite zulässig.
require_once __DIR__ . '/../Queue/ScanQueue.php';
$devices = $db->all('device', ['removed_at' => null], 10000);
$checkCredentialRows = isAdmin() ? $db->all('credential', [], 10000) : [];
$checkNotice = isAdmin() ? ($_SESSION['rack_check_notice'] ?? null) : null;
unset($_SESSION['rack_check_notice']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireAdmin();
    checkCsrf();
    $rack = positiveId($_POST['rack'] ?? null);
    if ($rack < 1 || $rack > 3) {
        http_response_code(400);
        exit('Ungültiges Rack.');
    }
    $mode = (string) ($_POST['mode'] ?? '');
    try {
        if ($mode === 'dismiss_notice') {
            unset($_SESSION['rack_check_notice']);
            redirect('index.php#rack-' . $rack);
        }
        $rackDevices = array_values(array_filter($devices, static fn(array $device): bool => rackScanPosition($device['rack_position'])[0] === $rack));

        if ($mode === 'check_device') {
            $deviceId = positiveId($_POST['device_id'] ?? null);
            $target = null;
            foreach ($rackDevices as $candidate) {
                if ((int) $candidate['id'] === $deviceId && $candidate['removed_at'] === null) {
                    $target = $candidate;
                    break;
                }
            }
            if ($target === null) throw new RuntimeException('Gerät nicht im ausgewählten Rack gefunden.');
            if ((int) ($target['check_excluded'] ?? 0) === 1) {
                throw new RuntimeException('Gerät ist von automatischen Prüfungen ausgeschlossen. Schloss zuerst öffnen.');
            }
            $ip = trim((string) ($target['management_ip'] ?? ''));
            if (!filter_var($ip, FILTER_VALIDATE_IP)) {
                throw new RuntimeException('Für das Gerät ist keine gültige Management-IP hinterlegt.');
            }
            $settings = rackEditableConfig($rack, [$target], $checkCredentialRows);
            [$defaults, $primary, $retries] = rackExecutionPlans($db, [$target], $settings, false);
            $jobId = (new ScanQueue())->enqueue($rack, 'check', $defaults, $primary, $retries, [], true);
            $_SESSION['rack_check_notice'] = [
                'rack' => $rack, 'success' => true,
                'message' => 'Gerät ' . ($target['hostname'] ?: $ip) . ' für eine Einzelprüfung eingereiht (Auftrag #' . $jobId . ').',
                'failures' => [], 'registered' => [], 'registered_count' => 0,
            ];
        } elseif ($mode === 'toggle_exclusion') {
            $deviceId = positiveId($_POST['device_id'] ?? null);
            $exclude = (string) ($_POST['exclude'] ?? '');
            if ($deviceId < 1 || !in_array($exclude, ['0', '1'], true)) {
                throw new RuntimeException('Ungültige Geräte- oder Schloss-Auswahl.');
            }
            // Derselbe Lock wie beim Check verhindert Änderungen während eines Prüflaufs.
            $lock = RackCheckLock::acquire();
            try {
                // Gerätezugehörigkeit unter dem Lock frisch prüfen (nicht aus altem HTML übernehmen).
                $currentDevice = $db->get('device', $deviceId);
                if ($currentDevice === null || $currentDevice['removed_at'] !== null
                    || rackScanPosition($currentDevice['rack_position'])[0] !== $rack) {
                    throw new RuntimeException('Dieses Gerät gehört nicht mehr zum ausgewählten Rack.');
                }
                if ((int) ($currentDevice['check_excluded'] ?? 0) !== (int) $exclude) {
                    $db->update('device', $deviceId, ['check_excluded' => (int) $exclude]);
                }
            } finally {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
            // Der neue Schlosszustand ist direkt nach dem Redirect sichtbar.
        } else {
            // Queue-Annahme bleibt auch möglich, während der tägliche systemd-
            // Check läuft: erst der Worker synchronisiert beim Speichern per flock.
            // Neue Ausschlüsse werden vor jedem Geräteversuch erneut geprüft.
            $devices = $db->all('device', ['removed_at' => null], 10000);
            $rackDevices = array_values(array_filter($devices, static fn(array $device): bool => rackScanPosition($device['rack_position'])[0] === $rack));
            $action = (string) ($_POST['action'] ?? '');
            if (!in_array($action, ['check', 'scan'], true)) {
                throw new RuntimeException('Bitte „Prüfen“ oder „IP-Scan + Prüfen“ auswählen.');
            }
            $includeScan = $action === 'scan';
            if ($mode === 'default') {
                $settings = rackEditableConfig($rack, $rackDevices, $checkCredentialRows);
            } elseif ($mode === 'custom') {
                $raw = (string) ($_POST['settings_json'] ?? '');
                if (strlen($raw) > 64_000) {
                    throw new RuntimeException('JSON-Konfiguration darf maximal 64 KB groß sein.');
                }
                $settings = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
            } else {
                throw new RuntimeException('Unbekannte Prüfaktion.');
            }
            [$defaults, $primary, $retries, $skipped, $scanOnlyIps, $scanSize, $skippedExcluded] = rackExecutionPlans(
                $db, $rackDevices, $settings, $includeScan
            );
            foreach ($rackDevices as $device) {
                if ((int) ($device['check_excluded'] ?? 0) !== 1 && !filter_var(trim((string) $device['management_ip']), FILTER_VALIDATE_IP)) {
                    ++$skipped;
                }
            }
            // Ab hier keine Python-Aufrufe mehr im HTTP-Request. Der
            // dauerhafte systemd-Worker verarbeitet jedes Gerät separat.
            // Gerade deshalb können die anderen Racks parallel eingereiht werden.
            $jobId = (new ScanQueue())->enqueue(
                $rack, $action, $defaults, $primary, $retries, $scanOnlyIps
            );
            $message = "Rack $rack: Auftrag #$jobId eingereiht (" . count($primary) . " Geräte/IPs).";
            if ($skippedExcluded) $message .= " $skippedExcluded ausgeschlossen.";
            if ($skipped) $message .= " $skipped übersprungen.";
            $failures = [];
            $registered = [];
            $_SESSION['rack_check_notice'] = [
                'rack' => $rack, 'success' => true,
                'message' => $message,
                'failures' => array_slice($failures, 0, 20),
                'registered' => array_slice($registered, 0, 40),
                'registered_count' => 0,
            ];
        }
    } catch (Throwable $error) {
        $safeMessage = $error instanceof JsonException ? 'Ungültige JSON-Konfiguration: ' . $error->getMessage()
            : (($error instanceof RuntimeException || $error instanceof InvalidArgumentException) && !$error instanceof PDOException
                ? $error->getMessage() : 'Der Prüfauftrag konnte nicht verarbeitet werden.');
        if ($error instanceof PDOException || !($error instanceof RuntimeException || $error instanceof InvalidArgumentException || $error instanceof JsonException)) {
            error_log('[NetLab Guardian] Prüfauftrag: ' . get_class($error));
        }
        $_SESSION['rack_check_notice'] = [
            'rack' => $rack, 'success' => false, 'message' => $safeMessage,
            'failures' => [], 'registered' => [], 'registered_count' => 0,
        ];
    }
    redirect('index.php#rack-' . $rack);
}

// Nach der POST-Verarbeitung die aktuelle Statistik berechnen.
require __DIR__ . '/monitoring.php';
// Neu per TCP erreichte Geräte sind bereits während des Scans Inventareinträge.
// Deshalb werden sie ohne künstlichen Aufschub in der Rack-Ansicht dargestellt.
