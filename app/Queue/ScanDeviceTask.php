<?php
declare(strict_types=1);
require_once __DIR__ . '/../Support/DeviceEndpoint.php';

/** Geräteschritt des asynchronen Workers; wird isoliert pro Task gestartet. */
/** Ein einziges Gerät prüfen; Unbekannte erhalten expliziten TCP-Status. */
function scanDeviceTask(ScanQueue $queue, DBInternalAPI $db, array $task, array $config): array
{
    $ensureActive = static function () use ($queue, $task): void {
        if (!$queue->isTaskRunning((int) $task['id'])) {
            throw new RuntimeException('Scan wurde abgebrochen.');
        }
    };
    $ensureActive();
    $ip = (string) $task['ip'];
    $plan = $config['plans'][$ip] ?? null;
    if (!is_array($plan) || ($plan['ip'] ?? null) !== $ip) {
        throw new RuntimeException('Geräteplan nicht gefunden.');
    }
    $isDiscovery = (int) $task['is_discovery'] === 1;
    $known = null;
    $registeredEarly = false;
    foreach ($db->all('device', ['removed_at' => null], 10000) as $device) {
        if (rackDeviceEndpoint($device) === $ip) {
            $known = $device;
            break;
        }
    }
    if ($known && (int) ($known['check_excluded'] ?? 0) === 1) {
        return ['skipped', 'Gerät ist inzwischen von Prüfungen ausgeschlossen.', false];
    }

    if ($isDiscovery && $known === null) {
        // Keine Massen-Vorfilterung mehr im Webrequest. Jeder TCP-Test ist ein
        // eigener Schritt der Queue, mit begrenzter Wiederholung pro IP.
        $queue->stage((int) $task['id'], 'Telnet-Port wird geprüft');
        [, $port] = rackEndpointParts($ip);
        $reachable = rackProbeUnknownIps([$ip => $port], $ensureActive);
        if (!isset($reachable[$ip])) {
            return ['unreachable', 'TCP-Port ' . $port . ' reagiert derzeit nicht (2 Versuche).', false];
        }
        $ensureActive();
        // Nach dem TCP-Portcheck muss der Telnet-Server die kurz belegte VTY
        // freigeben können, bevor ein Loginversuch startet.
        // Ein offener Telnet-/SSH-Port beweist Erreichbarkeit, NICHT Authentifizierung.
        // Schon jetzt vorläufig registrieren: das Inventar soll sofort reagieren,
        // auch wenn später Login/EXEC-Prüfung scheitert.
        $registeredEarly = rackRegisterReachableIp($db, $ip, (int) $task['rack']);
        if ($registeredEarly) {
            $queue->markRegistered((int) $task['id']);
        }
        usleep(400_000);
    }

    $ensureActive();
    $queue->stage((int) $task['id'], 'Telnet-/SSH-Anmeldung und CLI-Prüfung');
    // Zeitlimit NUR für diesen einen Python-Geräteprozess, nicht für das Rack.
    $credentialCount = count($plan['credentials'] ?? []) + count($config['retries'][$ip] ?? []);
    // Separater Enable-Pool kann bei erforderlichen Privilegien zu neuen
    // Telnet-Sitzungen führen. Die Laufzeit berücksichtigt dessen Größe.
    $enableCount = count($config['defaults']['enable_secrets'] ?? []);
    // Harte Obergrenze für Login, CLI-Befehle und Fallbacks zusammen.
    // Einzelne Befehls-Timeouts werden in python_scripts/commands.py festgelegt.
    $perDeviceTimeout = min(900, max(600, 600 + 20 * $credentialCount + 20 * $enableCount));
    $check = static function (array $onePlan) use ($config, $queue, $perDeviceTimeout, $ensureActive): array {
        $ensureActive();
        $batches = rackCheckBatches([$onePlan], $config['defaults']);
        $result = executeRackCheck($batches[0], $perDeviceTimeout, $ensureActive);
        $ensureActive();
        return $result[$onePlan['ip']] ?? [
            'status' => 'error', 'authenticated' => false,
            'issues' => [['command' => '_transport', 'code' => 'missing_result',
                'message' => 'Python lieferte kein Geräteergebnis', 'details' => '']],
            'evaluated_commands' => [],
        ];
    };

    try {
        $result = $check($plan);
        $totalLoginAttempts = max(0, (int) ($result['login_attempts'] ?? 0));
        // Ein erfolgreicher Login ohne #-Rechte ist aussagekräftiger als ein
        // späteres abgewiesenes Passwort. Trotzdem alle weiteren gespeicherten
        // Passwortvarianten ausprobieren, falls eine bereits # erreicht.
        $confirmedLogin = (($result['login_succeeded'] ?? false) === true) ? $result : null;
        foreach ($config['retries'][$ip] ?? [] as $retry) {
            if (!rackCanRetryCredential($result)) break;
            $queue->stage((int) $task['id'], 'Weitere gespeicherte Credentials prüfen');
            $result = $check($retry);
            $totalLoginAttempts += max(0, (int) ($result['login_attempts'] ?? 0));
            if (($result['login_succeeded'] ?? false) === true) {
                $confirmedLogin = $result;
            }
        }
        if ($confirmedLogin !== null && rackCanRetryCredential($result)
            && ($result['login_succeeded'] ?? false) !== true) {
            $result = $confirmedLogin;
        }
        $result['login_attempts'] = $totalLoginAttempts;
    } catch (RuntimeException $error) {
        if (str_contains($error->getMessage(), 'nach ' . $perDeviceTimeout . ' Sekunden abgebrochen')) {
            $ensureActive();
            recordScanFailure($db, $ip, 'scan_timeout', 'Zeitlimit der Geräteprüfung',
                'Geräteprüfung nach ' . $perDeviceTimeout . ' Sekunden abgebrochen.');
            return ['timeout', 'Gerät hat die Zeitgrenze von ' . $perDeviceTimeout . ' Sekunden überschritten.', $registeredEarly];
        }
        throw $error;
    }

    // Persistenz pro Gerät statt erst nach kompletter Rack-Prüfung.
    // Die gemeinsame Gerätesperre hält der Supervisor über alle Kinder.
    // Einzelne DB-Commits erfolgen unabhängig, unmittelbar pro Gerät.
    $ensureActive();
    $queue->stage((int) $task['id'], 'Ergebnis wird ins Inventar gespeichert');
    $all = $db->all('device', ['removed_at' => null], 10000);
    [$counts, $failures, $registered] = saveRackCheckResults(
        $db, $all, [$plan], $config['retries'], [$ip => $result], (int) $task['rack'],
        $isDiscovery ? [$ip => true] : [],
        $config['defaults']['enable_secrets'] ?? []
    );
    // Auch der kurze öffentliche Queue-Status darf niemals Passwortteile
    // aus unerwarteten CLI-Fehlertexten übernehmen.
    $privateTokens = [];
    foreach ($config['defaults']['enable_secrets'] ?? [] as $secret) {
        if (is_string($secret) && $secret !== '') $privateTokens[$secret] = true;
    }
    foreach ([$plan, ...($config['retries'][$ip] ?? [])] as $candidatePlan) {
        foreach ($candidatePlan['credentials'] ?? [] as $entry) {
            if (!is_array($entry)) $entry = ['password' => $entry];
            foreach (['password', 'enable_secret'] as $key) {
                if (is_string($entry[$key] ?? null) && $entry[$key] !== '') {
                    $privateTokens[$entry[$key]] = true;
                }
            }
        }
    }
    $outcome = rackCheckOutcome($result, array_keys($privateTokens));
    $registeredNow = $registeredEarly || count($registered) > 0;
    $state = $outcome['status'];
    if ($state === 'ok' && ($counts['error'] ?? 0) > 0) {
        return ['warning', 'Geräteidentität nicht eindeutig; Seriennummer bereits aktiv.', $registeredNow];
    }
    if ($state === 'ok') {
        // Password-only-VTY validiert das Passwort, aber NICHT den in NetLab
        // gespeicherten Benutzernamen. Das im UI ausdrücklich kenntlich machen.
        if (($result['authentication_method'] ?? '') === 'no_login') {
            $note = 'CLI ohne Anmeldung erreichbar; Geräteprüfung ohne Befund.';
        } elseif (($result['authentication_method'] ?? '') === 'vty_password_only') {
            $note = 'VTY-Zugang und CLI-Befehle geprüft; keine Auffälligkeiten.';
        } else {
            $note = 'CLI erreichbar und Geräteprüfung ohne Befund.';
        }
        if (!empty($result['skipped_commands'])) {
            $note .= ' Modellabhängige Befehle übersprungen: ' .
                implode(', ', array_slice($result['skipped_commands'], 0, 4)) . '.';
        }
        return ['ok', $registeredNow ? 'Neu registriert. ' . $note : $note, $registeredNow];
    }
    if ($state === 'authentication_failed') {
        $attempts = max(0, (int) ($result['login_attempts'] ?? 0));
        return ['authentication_failed', 'Cisco-EXEC-Anmeldung nicht bestätigt' .
            ($attempts > 0 ? " ($attempts gespeicherte Zugangsversuche)" : '') .
            '. Möglich sind eine abgelehnte Kombination oder ein nicht erkannter Telnet-Dialog.', $registeredNow];
    }
    if ($state === 'unreachable') {
        return ['unreachable', 'Telnet-/SSH-Port war erreichbar, Python-Verbindung scheiterte.', $registeredNow];
    }
    $first = $outcome['issues'][0] ?? [];
    $code = (string) ($first['code'] ?? 'check_failed');
    $humanMessages = [
        'unverified_telnet_session' => 'Kein bekannter Telnet-Login-/EXEC-Prompt erkannt; alle gespeicherten Zugänge wurden geprüft.',
        'telnet_login_unconfigured' => 'Telnet-VTY verlangt Login, aber ein Passwort fehlt in der Gerätekonfiguration.',
        'cli_mode_invalid' => 'Anmeldung/CLI-Modus konnte nicht verifiziert werden.',
        'cli_privileges' => 'Befehle benötigen zusätzliche CLI-Rechte (Enable).',
        'enable_secret_rejected' => 'Telnet-Login erfolgreich, aber kein gültiges Enable-Secret gefunden.',
        'connection_error' => 'Geräteverbindung fehlgeschlagen.',
        'telnet_no_response' => 'Telnet-Banner/EXEC-Prompt fehlt. Möglich sind belegte VTY-Lines, eine parallele PuTTY-Sitzung oder ein Netzwerk-Timeout.',
        'telnet_vty_busy' => 'Das Gerät meldet, dass alle VTY-Leitungen belegt sind. Parallele Sitzungen prüfen.',
    ];
    return ['warning', $humanMessages[$code] ?? ('Geräteprüfung meldet: ' . substr((string) ($first['message'] ?? 'Fehler'), 0, 160)), $registeredNow];
}


/** Fehlgeschlagene Scan-Ausführung ist ein Prüfbefund, kein Hardwaredefekt. */
function recordScanFailure(DBInternalAPI $db, string $ip, string $code, string $title, string $detail): void
{
    [$address, $port] = rackEndpointParts($ip);
    $device = $db->all('device', ['management_ip' => $address, 'management_port' => $port, 'removed_at' => null], 1)[0] ?? null;
    if (!$device) return; // Unbelegte IPs niemals als Geräte anlegen.
    $issue = ['command' => '_system', 'code' => $code, 'message' => $title, 'details' => $detail];
    $outcome = rackCheckOutcome(['status' => 'error', 'issues' => [$issue], 'evaluated_commands' => []], []);
    // Abgebrochene/fehlgeschlagene Prüfungen dürfen frühere Befunde nicht lösen.
    $outcome['valid_response'] = false;
    $db->syncPythonIssues((int) $device['id'], [rackIssueSourceKey($issue) => [
        'type' => 'Python-Check: ' . $title, 'description' => $detail,
    ]], $outcome, [
        'last_command_log' => json_encode([['command' => 'Prüfausführung', 'status' => 'failed', 'detail' => $detail]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        'last_command_log_at' => gmdate('Y-m-d H:i:s'),
        'last_authentication_method' => null,
    ]);
}
