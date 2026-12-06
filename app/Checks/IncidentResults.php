<?php
declare(strict_types=1);
require_once __DIR__ . '/../Support/DeviceEndpoint.php';

function rackIssueText(string $text, array $passwords, int $limit = 1600): string
{
    foreach ($passwords as $password) {
        if ($password !== '') {
            $text = str_replace($password, '[Passwort verborgen]', $text);
        }
    }
    $text = preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $text) ?? 'Ungültige Diagnosemeldung';
    // mbstring ist nicht auf jedem PHP-Server installiert.
    return trim(function_exists('mb_substr')
        ? mb_substr($text, 0, $limit, 'UTF-8')
        : substr($text, 0, $limit));
}

/**
 * Normiert einen Python-Check in einzelne Geräte-Issues.
 * Die neue Python-Schnittstelle liefert status, issues und evaluated_commands.
 * evaluated_commands sagt PHP exakt, für welche Befehle frühere Fehler
 * tatsächlich als behoben gelten dürfen. Fehlende/ungültige Antworten
 * schließen aus Sicherheitsgründen keine bestehenden Diagnose-Issues.
 */
function rackCheckOutcome(mixed $response, array $passwords): array
{
    $issue = static function (string $command, string $code, string $title, string $details): array {
        return ['command' => $command, 'code' => $code, 'message' => $title, 'details' => $details];
    };
    $invalid = static function (string $code, string $details) use ($issue, $passwords): array {
        return [
            'status' => 'error',
            'issues' => [$issue('_transport', $code, 'Python-Prüfung fehlgeschlagen', rackIssueText($details, $passwords))],
            'evaluated' => [],
            'structured' => false,
            'valid_response' => false,
        ];
    };
    if (!is_array($response)) {
        return $invalid('missing_result', 'Für dieses Gerät wurde kein gültiges Prüfergebnis zurückgegeben.');
    }
    $status = $response['status'] ?? null;
    $statusDetail = null;
    if (is_array($status) && array_is_list($status)) {
        $statusDetail = $status[1] ?? null;
        $status = $status[0] ?? null;
    }
    if (in_array($status, ['unreachable', 'authentication_failed'], true)) {
        $title = $status === 'unreachable' ? 'Gerät nicht erreichbar' : 'Anmeldung nicht bestätigt';
        $detail = $status === 'unreachable'
            ? 'Das Gerät war beim Netzwerkcheck nicht erreichbar.'
            : 'Kein bestätigter Cisco-EXEC-Prompt. Das kann an abgewiesenen Zugangsdaten oder einem unbekannten Telnet-Login-Dialog liegen.';
        return [
            'status' => $status,
            'issues' => [$issue('_transport', $status, $title, $detail)],
            'evaluated' => [],
            'structured' => false,
            'valid_response' => true,
        ];
    }
    if (!in_array($status, ['ok', 'error'], true)) {
        return $invalid('unknown_status', 'Python hat keinen bekannten Prüfstatus geliefert.');
    }

    // Eine strukturierte Rückgabe ist atomar gültig oder wird nicht zur
    // automatischen Auflösung vorhandener Issues verwendet.
    if (array_key_exists('issues', $response) || array_key_exists('evaluated_commands', $response)) {
        $rawIssues = $response['issues'] ?? null;
        $rawEvaluated = $response['evaluated_commands'] ?? null;
        if (!is_array($rawIssues) || !array_is_list($rawIssues) || count($rawIssues) > 2000 ||
            !is_array($rawEvaluated) || !array_is_list($rawEvaluated) || count($rawEvaluated) > 100) {
            return $invalid('invalid_issues', 'Python hat eine unvollständige Diagnoseliste geliefert.');
        }
        $evaluated = [];
        foreach ($rawEvaluated as $command) {
            if (!is_string($command) || strlen($command) > 256 || trim($command) === '') {
                return $invalid('invalid_issues', 'Ungültiger Befehl in evaluated_commands.');
            }
            $normalized = strtolower(implode(' ', preg_split('/\s+/', trim($command))));
            $evaluated[$normalized] = true;
        }
        // Nur ausgewertete Befehle dürfen frühere Hardwaremeldungen schließen.
        // Nicht vorhandene CLI-Befehle dürfen dagegen eigene alte
        // Unsupported-Command-Incidents beheben, nie Hardware-Issues.
        $rawSkipped = $response['skipped_commands'] ?? [];
        if (!is_array($rawSkipped) || !array_is_list($rawSkipped) || count($rawSkipped) > 100) {
            return $invalid('invalid_issues', 'Ungültige übersprungene Befehle.');
        }
        $skipped = [];
        foreach ($rawSkipped as $command) {
            if (!is_string($command) || trim($command) === '' || strlen($command) > 256) {
                return $invalid('invalid_issues', 'Ungültiger übersprungener Befehl.');
            }
            $skipped[strtolower(implode(' ', preg_split('/\s+/', trim($command))))] = true;
        }
        $rawCompleted = $response['completed_commands'] ?? [];
        if (!is_array($rawCompleted) || !array_is_list($rawCompleted) || count($rawCompleted) > 100) {
            return $invalid('invalid_issues', 'Ungültige Liste abgeschlossener Prüfungen.');
        }
        $completed = [];
        foreach ($rawCompleted as $command) {
            if (!is_string($command) || trim($command) === '' || strlen($command) > 256) {
                return $invalid('invalid_issues', 'Ungültiger abgeschlossener Befehl.');
            }
            $completed[] = strtolower(implode(' ', preg_split('/\s+/', trim($command))));
        }
        $issues = [];
        foreach ($rawIssues as $row) {
            if (!is_array($row) || !isset($row['code'], $row['command'], $row['message']) ||
                !is_string($row['code']) || !is_string($row['command']) || !is_string($row['message']) ||
                !preg_match('/^[a-z][a-z0-9_.-]{0,100}$/D', $row['code']) ||
                strlen($row['command']) > 256 || trim($row['command']) === '' ||
                trim($row['message']) === '' || !is_string($row['details'] ?? '')) {
                return $invalid('invalid_issues', 'Python hat einen ungültigen Diagnoseeintrag geliefert.');
            }
            $command = strtolower(implode(' ', preg_split('/\s+/', trim($row['command']))));
            $issues[] = $issue(
                $command,
                $row['code'],
                rackIssueText($row['message'], $passwords, 180),
                rackIssueText($row['details'] ?? '', $passwords)
            );
        }
        if (($status === 'ok' && $issues) || ($status === 'error' && !$issues)) {
            return $invalid('invalid_issues', 'Status und Diagnoseliste widersprechen sich.');
        }
        return [
            'status' => $status,
            'issues' => $issues,
            'evaluated' => array_keys($evaluated),
            'skipped' => array_keys($skipped),
            'completed' => array_values(array_unique($completed)),
            'structured' => true,
            'valid_response' => true,
        ];
    }

    // Übergang für alte device_checker.py-Versionen: eine gemeinsame Meldung.
    // Andere, separat gespeicherte Diagnosen ohne vollständige Prüfliste
    // niemals versehentlich schließen.
    if ($status === 'ok') {
        return ['status' => 'ok', 'issues' => [], 'evaluated' => [],
            'structured' => false, 'valid_response' => true];
    }
    $details = '';
    foreach ([$response['output'] ?? null, $statusDetail, $response['error'] ?? null] as $candidate) {
        if (is_string($candidate) && trim($candidate) !== '') {
            $details = $candidate;
            break;
        }
    }
    return [
        'status' => 'error',
        'issues' => [$issue('_transport', 'legacy_error', 'Allgemeiner Python-Fehler',
            rackIssueText($details ?: 'Python hat einen Fehler gemeldet.', $passwords))],
        'evaluated' => [],
        'structured' => false,
        'valid_response' => true,
    ];
}

/** Eine stabile, eindeutige Kennung pro Befehl und Fehler. */
function rackIssueSourceKey(array $issue): string
{
    return 'python|' . rawurlencode($issue['command']) . '|' . rawurlencode($issue['code']);
}

/** Anzeigename und Befehl aus dem stabilen Python-Schlüssel lesen. */
function rackIncidentCommand(?string $sourceKey): string
{
    if (!$sourceKey || !str_starts_with($sourceKey, 'python|')) {
        return 'Manuell';
    }
    $parts = explode('|', $sourceKey, 3);
    if (count($parts) !== 3) return 'Python';
    $command = rawurldecode($parts[1]);
    return str_starts_with($command, '_') ? 'Systemprüfung' : $command;
}

/** UTC-Zeiten aus SQLite für die lokale Anzeige (Österreich) formatieren. */
function rackIncidentDate(?string $value): string
{
    if (!$value) return '—';
    try {
        $date = new DateTimeImmutable($value, new DateTimeZone('UTC'));
        return $date->setTimezone(new DateTimeZone('Europe/Vienna'))->format('d.m.Y H:i');
    } catch (Exception) {
        return '—';
    }
}

/** Liefert auch für automatisch erfasste Rack-Geräte ohne HE die Rack-Nummer. */
function rackScanPosition(?string $position): array
{
    [$rack, $unit] = rackAndUnit($position);
    if ($rack !== null) return [$rack, $unit];
    if (preg_match('/^Rack ([1-3]) \/ Ohne HE$/D', trim((string) $position), $match)) {
        return [(int) $match[1], null];
    }
    return [null, null];
}

/** Speichert ausschließlich plausible, erfolgreich gelesene Inventarfelder. */
function rackSaveDiscoveredMetadata(DBInternalAPI $db, int $id, array $device, mixed $metadata, array $passwords): void
{
    if (!is_array($metadata)) return;
    $limits = [
        'hostname' => 80, 'model' => 120, 'firmware' => 120,
        'serial_number' => 120, 'os_family' => 100,
        'uptime' => 180, 'software_image' => 250, 'software_feature_set' => 120,
        'license_name' => 120, 'license_type' => 120,
        'license_state' => 120, 'license_validity' => 120,
    ];
    $updates = [];
    foreach ($limits as $key => $limit) {
        $value = $metadata[$key] ?? null;
        if (!is_string($value) || trim($value) === '') continue;
        $value = rackIssueText($value, $passwords, $limit);
        if ($value === '' || str_contains($value, '[Passwort verborgen]')) continue;
        if ($key === 'hostname') {
            if (!preg_match('/^[a-zA-Z0-9][a-zA-Z0-9_.-]{0,79}$/D', $value)) continue;
            $updates['discovered_hostname'] = $value;
            // Der vom Cisco-Gerät bestätigte Hostname ist beim Check die
            // aktuelle Wahrheit – auch bei bereits erfassten Geräten. Bisher
            // wurden lediglich leere und Scan-Placeholder überschrieben.
            // Keine Änderung bei Login-/Transportfehlern: diese Routine wird
            // nur für gültige CLI-Inventarisierungsergebnisse aufgerufen.
            $updates['hostname'] = $value;
        } elseif ($key === 'serial_number') {
            // UNIQUE-Constraint: Bei einem Konflikt nicht den ganzen Check verwerfen.
            $assigned = $db->all('device', ['serial_number' => $value], 1);
            if ((trim((string) ($device['serial_number'] ?? '')) === '' || strcasecmp((string) $device['serial_number'], $value) === 0) && (!$assigned || (int) $assigned[0]['id'] === $id)) {
                $updates[$key] = $value;
            }
        } else {
            $updates[$key] = $value;
        }
    }
    // Bei einem nachgewiesenen Image-Wechsel keine alte Feature-Set-Angabe behalten.
    if (isset($updates['software_image']) && $updates['software_image'] !== ($device['software_image'] ?? null)
        && !isset($updates['software_feature_set'])) $updates['software_feature_set'] = null;
    // Die Geräteklasse (Switch/Router/Sonstiges) wird bei einem eindeutig
    // erkannten Modell übernommen; bei unklarer Ausgabe vorhandenen Wert behalten.
    if (in_array($metadata['device_type'] ?? null, ['Switch', 'Router', 'Sonstiges'], true)
        && (($device['device_type'] ?? '') !== $metadata['device_type'])) {
        $updates['device_type'] = $metadata['device_type'];
    }
    if ($updates) {
        $updates['last_discovered_at'] = gmdate('Y-m-d H:i:s');
        $db->update('device', $id, $updates);
    }
}

/**
 * Bereits nach bestätigtem TCP-Handshake eine IP sichtbar machen.
 * NICHT als erfolgreich authentifiziert markieren: die Netzadresse ist
 * vorläufig erkannt, Gerätetyp und HE müssen gegebenenfalls geprüft werden.
 * Die kurze Dateisperre schützt die HE-Zuteilung bei parallelen Kindprozessen.
 * @return bool true wenn ein neuer Inventareintrag entstanden ist
 */
function rackRegisterReachableIp(DBInternalAPI $db, string $ip, int $rack): bool
{
    // Benutzerdefinierte discover.ranges dürfen von 10.78.<rack>.0/24
    // abweichen. Entscheidend ist die validierte IPv4-Zieladresse und
    // das gewählte Rack, nicht das zufällige Adressschema des Testlabors.
    [$address, $port] = rackEndpointParts($ip);
    if ($rack < 1 || $rack > 3) {
        throw new InvalidArgumentException('Ungültige IPv4-Adresse oder Rack für vorläufige Registrierung.');
    }
    $path = ProjectPaths::storage() . '/scan_registration.lock';
    $lock = @fopen($path, 'c');
    if (!is_resource($lock)) {
        throw new RuntimeException('Inventarsperre kann nicht geöffnet werden.');
    }
    try {
        if (!flock($lock, LOCK_EX)) {
            throw new RuntimeException('Inventarsperre konnte nicht gesetzt werden.');
        }
        $devices = $db->all('device', ['removed_at' => null], 10000);
        $occupied = [];
        foreach ($devices as $device) {
            if (rackDeviceEndpoint($device) === $ip) return false;
            [$deviceRack, $unit] = rackScanPosition($device['rack_position'] ?? null);
            if ($deviceRack === $rack && $unit !== null) $occupied[$unit] = true;
        }
        $unit = null;
        for ($candidate = 1; $candidate <= 30; ++$candidate) {
            if (!isset($occupied[$candidate])) {
                $unit = $candidate;
                break;
            }
        }
        $position = $unit === null ? "Rack $rack / Ohne HE" : "Rack $rack / HE $unit";
        $db->insert('device', [
            'hostname' => 'Scan-' . str_replace('.', '-', $ip),
            'device_type' => 'Unbekannt',
            'management_ip' => rackEndpointParts($ip)[0],
            'management_port' => rackEndpointParts($ip)[1],
            'rack_position' => $position,
            'notes' => 'IP-Scan: TCP-Port erreichbar. Anmeldung/CLI noch nicht bestätigt; '
                . 'Gerätetyp und ' . ($unit === null ? 'HE' : 'vorläufige HE') . ' bitte prüfen.',
        ]);
        return true;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/**
 * Speichert Check-Fehler der vorhandenen Geräte und legt durch den IP-Scan
 * neu erkannte Geräte automatisch im ausgewählten Rack an. Eine IP wird nur
 * nach einer tatsächlichen Antwort des Python-Checks übernommen (ok,
 * authentication_failed oder error), niemals bei unreachable/fehlender Antwort.
 * Der persistente Scan-Worker registriert bereits vorläufig direkt nach
 * positivem TCP-Handshake via rackRegisterReachableIp().
 * Bereits inventarisierte IPs werden weder verschoben noch doppelt angelegt.
 * Die HE ist mangels physischer Erkennung zunächst eine vorläufige Zuordnung.
 */
function saveRackCheckResults(
    DBInternalAPI $db,
    array $knownDevices,
    array $plans,
    array $retries,
    array $results,
    int $rack,
    array $scanOnlyIps,
    array $enableSecrets = []
): array {
    $devicesByIp = [];
    $occupiedUnits = [];
    foreach ($knownDevices as $device) {
        $ip = trim((string) $device['management_ip']);
        if (filter_var($ip, FILTER_VALIDATE_IP)) {
            $devicesByIp[rackDeviceEndpoint($device)] = $device;
        }
        [$deviceRack, $unit] = rackScanPosition($device['rack_position'] ?? null);
        if ($deviceRack === $rack && $unit !== null) {
            $occupiedUnits[$unit] = true;
        }
    }

    $passwords = [];
    // Eigenständige Enable-Secret-Tabelle bei jeder Incident-Ausgabe maskieren.
    foreach ($enableSecrets as $secret) {
        if (is_string($secret) && $secret !== '') $passwords[$secret] = $secret;
    }
    foreach ($plans as $plan) {
        foreach ($plan['credentials'] as $entry) {
            foreach (is_array($entry) ? [$entry['password'], $entry['enable_secret'] ?? ''] : [$entry] as $password) {
                if ($password !== '') $passwords[$password] = $password;
            }
        }
    }
    foreach ($retries as $options) {
        foreach ($options as $plan) {
            foreach ($plan['credentials'] as $entry) {
                foreach (is_array($entry) ? [$entry['password'], $entry['enable_secret'] ?? ''] : [$entry] as $password) {
                    if ($password !== '') $passwords[$password] = $password;
                }
            }
        }
    }
    // Längere Passwörter zuerst ersetzen, damit auch überlappende Werte maskiert werden.
    $passwords = array_values($passwords);
    usort($passwords, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));

    $counts = [];
    $failures = [];
    $registered = [];
    $withoutUnit = 0;
    foreach ($plans as $plan) {
        $ip = $plan['ip'];
        $outcome = rackCheckOutcome($results[$ip] ?? null, $passwords);
        $status = $outcome['status'];
        $device = $devicesByIp[$ip] ?? null;
        if ($device === null) {
            // Nur tatsächlich erreichte IP-Scan-Ziele registrieren. Die Verbindung
            // zu Port 23 wurde zuvor geprüft; Python muss einen Status liefern.
            // Inaktive, unbelegte oder nicht antwortende IPs bleiben ignoriert.
            if (!isset($scanOnlyIps[$ip]) ||
                !$outcome['valid_response'] ||
                !is_array($results[$ip] ?? null) ||
                !in_array($status, ['ok', 'authentication_failed', 'error'], true)) {
                continue;
            }
            $rawStatus = $results[$ip]['status'] ?? null;
            if (is_array($rawStatus) && array_is_list($rawStatus)) {
                $rawStatus = $rawStatus[0] ?? null;
            }
            if (!in_array($rawStatus, ['ok', 'authentication_failed', 'error'], true)) {
                continue;
            }
            // Ein Transportfehler oder ein ungeprüfter übernommener Telnet-Prompt
            // ist kein Beleg für ein neu gefundenes Gerät. Auth-Fehler bedeuten
            // dagegen: Port/Anmeldedialog waren erreichbar, Passwort abgelehnt.
            if ($rawStatus !== 'authentication_failed' &&
                ($results[$ip]['cli_accessible'] ?? $results[$ip]['authenticated'] ?? false) !== true) {
                continue;
            }

            $unit = null;
            for ($candidate = 1; $candidate <= 30; ++$candidate) {
                if (!isset($occupiedUnits[$candidate])) {
                    $unit = $candidate;
                    $occupiedUnits[$candidate] = true;
                    break;
                }
            }
            $position = $unit === null ? "Rack $rack / Ohne HE" : "Rack $rack / HE $unit";
            if ($unit === null) ++$withoutUnit;
            $hostname = 'Scan-' . str_replace('.', '-', $ip);
            $deviceId = (int) $db->insert('device', [
                'hostname' => $hostname,
                'device_type' => 'Unbekannt',
                'management_ip' => rackEndpointParts($ip)[0],
                'management_port' => rackEndpointParts($ip)[1],
                'rack_position' => $position,
                'notes' => $unit === null
                    ? 'Automatisch per IP-Scan erkannt. Keine freie HE; Position und Gerätetyp bitte manuell zuweisen.'
                    : 'Automatisch per IP-Scan erkannt. HE vorläufig zugeordnet; Position und Gerätetyp bitte prüfen.',
            ]);
            $device = $db->get('device', $deviceId);
            $devicesByIp[$ip] = $device;
            $registered[] = ['id' => $deviceId, 'ip' => $ip, 'position' => $position];
        }
        $deviceId = (int) $device['id'];
        // Auch bei Diagnosefehlern können verlässlich gelesene Gerätefelder
        // übernommen werden; nicht aber nach Authentifizierungs-/Transportfehlern.
        if (is_array($results[$ip] ?? null)
            && in_array($status, ['ok', 'error'], true)
            && $outcome['valid_response']
            && is_array($results[$ip]['metadata'] ?? null)) {
            $metadata = $results[$ip]['metadata'];
            $serial = $metadata['serial_number'] ?? null;
            // Keine leeren, Platzhalter- oder virtuellen Null-Seriennummern als Identität verwenden.
            $validSerial = is_string($serial) && preg_match('/^[A-Za-z0-9][A-Za-z0-9_.\/-]{3,119}$/D', trim($serial))
                && !preg_match('/^(?:0+|F{4,}|N\/A|NONE|UNKNOWN|UNDEFINED|NOT[-_]?AVAILABLE|NOLICENSE|1234567890)$/iD', trim($serial))
                && rackIssueText(trim($serial), $passwords, 120) === trim($serial);
            unset($metadata['serial_number']);
            if ($validSerial && ($results[$ip]['cli_accessible'] ?? $results[$ip]['authenticated'] ?? false) === true) {
                $identity = $db->identifyDevice($deviceId, trim($serial));
                if ($identity['conflict']) {
                    // Bei doppelten (z.B. simulierten) Seriennummern niemals ein anderes aktives Gerät umziehen.
                    $outcome['issues'][] = ['command' => '_system', 'code' => 'duplicate_serial',
                        'message' => 'Seriennummer bereits einem aktiven Gerät zugeordnet',
                        'details' => 'Ausgelesene Seriennummer: ' . trim($serial) . '. Geräteidentität konnte nicht eindeutig zugeordnet werden.'];
                    $status = 'error';
                    $outcome['status'] = 'error';
                    $metadata = []; // kein fremdes Inventar überschreiben
                } elseif ($identity['changed']) {
                    $deviceId = $identity['id'];
                    $device = $db->get('device', $deviceId);
                    $registered[] = ['id' => $deviceId, 'ip' => $ip, 'position' => $device['rack_position']];
                }
            }
            rackSaveDiscoveredMetadata($db, $deviceId, $device, $metadata, $passwords);
            $device = $db->get('device', $deviceId) ?? $device;
            $devicesByIp[$ip] = $device;
        }
        // Das Protokoll enthält ausschließlich Befehl, vordefinierten Status
        // und einen kurzen Hinweis – niemals komplette CLI-/Login-Ausgaben.
        // Bei jedem neuen Ergebnis wird das Protokoll des Geräts ersetzt.
        $rawResult = $results[$ip] ?? [];
        if (!is_array($rawResult)) $rawResult = [];
        $deviceUpdates = [];
        $credentialIds = null;
        if (is_array($rawResult)) {
            $allowedStatuses = [
                'success' => true, 'unrecognised' => true, 'not_parsable' => true,
                'no_output' => true, 'access_denied' => true, 'failed' => true,
                'findings' => true, 'skipped' => true,
            ];
            $commandLog = [];
            $rawLog = $outcome['valid_response'] ? ($rawResult['command_results'] ?? []) : [];
            if (is_array($rawLog) && array_is_list($rawLog)) {
                foreach (array_slice($rawLog, 0, 80) as $entry) {
                    if (!is_array($entry) || !is_string($entry['command'] ?? null) ||
                        !is_string($entry['status'] ?? null) ||
                        !isset($allowedStatuses[$entry['status']]) ||
                        !is_string($entry['detail'] ?? null)) continue;
                    $command = rackIssueText($entry['command'], $passwords, 256);
                    if ($command === '') continue;
                    $commandLog[] = [
                        'command' => $command,
                        'status' => $entry['status'],
                        'detail' => rackIssueText($entry['detail'], $passwords, 160),
                        'optional' => ($entry['optional'] ?? false) === true,
                    ];
                }
            }
            if (!$commandLog && in_array($status, ['error', 'unreachable', 'authentication_failed'], true)) {
                $commandLog[] = [
                    'command' => 'Verbindung / Anmeldung',
                    'status' => 'failed',
                    'detail' => match ($status) {
                        'authentication_failed' => 'Anmeldung nicht bestätigt' .
                            (isset($rawResult['login_attempts']) && (int) $rawResult['login_attempts'] > 0
                                ? ' (' . min(100, (int) $rawResult['login_attempts']) . ' Zugangsversuche)' : '') .
                            '; kein Cisco-EXEC-Prompt erreicht',
                        'unreachable' => 'Gerät nicht erreichbar; keine CLI-Befehle ausgeführt',
                        default => rackIssueText((string) ($outcome['issues'][0]['details'] ?? 'CLI-Prüfung nicht abgeschlossen'), $passwords, 160),
                    },
                ];
            }
            $deviceUpdates = [
                'last_command_log' => json_encode($commandLog, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'last_command_log_at' => gmdate('Y-m-d H:i:s'),
                'last_authentication_method' => null,
            ];
            if ($outcome['valid_response'] && ($rawResult['cli_accessible'] ?? false) === true) {
                $method = $rawResult['authentication_method'] ?? null;
                if (in_array($method, ['no_login', 'username_only', 'username_password', 'vty_password_only', 'ssh'], true)) {
                    $deviceUpdates['last_authentication_method'] = $method;
                }
                if (str_starts_with((string) ($device['notes'] ?? ''), 'IP-Scan: TCP-Port erreichbar.')) {
                    $deviceUpdates['notes'] = 'Per IP-Scan erkannt; CLI-Zugang bestätigt. Rack-/HE-Position bei Bedarf manuell bestätigen.';
                }
            }
            // Das Enable-Secret wird bewusst NICHT aus Login-Passwörtern geraten.
            // Python liefert nur den Index des tatsächlich akzeptierten Secrets
            // im übergebenen Pool. PHP ermittelt dazu die aktuelle DB-ID.
            if ($outcome['valid_response'] && ($rawResult['cli_accessible'] ?? false) === true) {
                $enableId = null;
                $secretIndex = $rawResult['enable_secret_index'] ?? null;
                if (is_int($secretIndex) && $secretIndex >= 0
                    && $secretIndex < count($enableSecrets)
                    && is_string($enableSecrets[$secretIndex])) {
                    $matchingSecret = (string) $enableSecrets[$secretIndex];
                    foreach ($db->all('enable_secret', [], 10000) as $entry) {
                        if (hash_equals((string) $entry['secret'], $matchingSecret)) {
                            $enableId = (int) $entry['id'];
                            break;
                        }
                    }
                }
                // Keine erfolgreiche Enable-Prüfung bedeutet "nicht bestätigt".
                $deviceUpdates['last_enable_secret_id'] = $enableId;
            }
            // Keine Zuordnung allein aufgrund einer globalen Credential-Liste.
            // Nur eine von Python zurückgemeldete DB-ID eines tatsächlich
            // erfolgreich verwendeten Logins gilt als verifiziert.
            if ($outcome['valid_response'] && ($rawResult['cli_accessible'] ?? false) === true
                && in_array($rawResult['authentication_method'] ?? null,
                    ['ssh', 'username_password', 'vty_password_only'], true)) {
                $credentialId = $rawResult['credential_id'] ?? null;
                $candidateIds = [];
                foreach ($plans as $candidatePlan) {
                    if (($candidatePlan['ip'] ?? '') !== $ip) continue;
                    foreach ($candidatePlan['credentials'] ?? [] as $entry) {
                        if (is_array($entry) && is_int($entry['id'] ?? null)) $candidateIds[$entry['id']] = true;
                    }
                }
                foreach ($retries[$ip] ?? [] as $retryPlan) {
                    foreach ($retryPlan['credentials'] ?? [] as $entry) {
                        if (is_array($entry) && is_int($entry['id'] ?? null)) $candidateIds[$entry['id']] = true;
                    }
                }
                if (is_int($credentialId) && isset($candidateIds[$credentialId])
                    && $db->get('credential', $credentialId) !== null) {
                    $credentialIds = [$credentialId];
                }
            } elseif ($outcome['valid_response'] && ($rawResult['cli_accessible'] ?? false) === true
                && in_array($rawResult['authentication_method'] ?? null,
                    ['no_login', 'username_only'], true)) {
                // Offene EXEC-Modi bestätigen keine gespeicherten Passwörter.
                $credentialIds = [];
            }
        }
        $counts[$status] = ($counts[$status] ?? 0) + 1;

        // Alle aktuellen Diagnosen genau einmal pro Gerät und stabiler Kennung.
        $desired = [];
        foreach ($outcome['issues'] as $item) {
            $key = rackIssueSourceKey($item);
            $command = $item['command'];
            $description = $item['details'] !== '' ? $item['details'] : $item['message'];
            if ($command !== '_transport' && $command !== '_system') {
                $description = $command . ': ' . $description;
            }
            $desired[$key] = [
                'type' => 'Python-Check: ' . $item['message'],
                'description' => function_exists('mb_substr')
                    ? mb_substr($description, 0, 1800, 'UTF-8')
                    : substr($description, 0, 1800),
            ];
        }
        // Die DB übernimmt Duplikat-Erkennung, Aktualisierung und sichere
        // Auflösung atomar. Andere als Python-Incidents bleiben unverändert.
        $db->syncPythonIssues($deviceId, $desired, $outcome, $deviceUpdates, $credentialIds);
        foreach ($desired as $fields) {
            $deviceName = trim((string) $device['hostname']);
            $failures[] = ($deviceName !== '' ? $deviceName . ' (' . $ip . ')' : $ip)
                . ': ' . $fields['type'] . ' – ' . $fields['description'];
        }
    }
    return [$counts, $failures, $registered, $withoutUnit];
}

/** Kleines Schloss direkt am Gerätenamen: geschlossen = Prüfung und Scan aus. */
