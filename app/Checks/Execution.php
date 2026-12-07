<?php
declare(strict_types=1);

/**
 * TCP-Discovery mit zwei kontrollierten Durchläufen.
 * Im alten Code waren bis zu 96 Sockets gleichzeitig nur 0,5 Sekunden offen.
 * Ein negatives Resultat war damit häufig bloß ein Timing-Problem.
 * Jeder Socket wird in allen Pfaden geschlossen; es werden keine VTY-Linien
 * dauerhaft gehalten. Es wird der konfigurierte Port jedes Ziels verwendet.
 * @param array<string,int> $targets IP => TCP-Port
 * @return array<string,bool> IP => erreichbar
 */
function rackProbeUnknownIps(array $targets, ?callable $tick = null): array
{
    foreach ($targets as $endpoint => $port) {
        [$address] = rackEndpointParts($endpoint);
        netlabRequireAllowedIp($address);
        if (!is_int($port) || $port < 1 || $port > 65535) throw new RuntimeException('Ungültiger TCP-Port.');
    }
    $reachable = [];
    // Ein zweiter Durchlauf vermeidet Aussetzer bei verzögertem TCP-Handshake.
    foreach ([1.5, 3.0] as $timeout) {
        if ($tick !== null) $tick();
        $remaining = array_diff_key($targets, $reachable);
        if (!$remaining) break;
        foreach (array_chunk($remaining, 24, true) as $batch) {
            if ($tick !== null) $tick();
            $pending = [];
            try {
                foreach ($batch as $ip => $port) {
                    [$address] = rackEndpointParts($ip);
                    $host = filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)
                        ? '[' . $address . ']' : $address;
                    $connection = @stream_socket_client(
                        'tcp://' . $host . ':' . (int) $port,
                        $errorNo, $errorText, $timeout,
                        STREAM_CLIENT_CONNECT | STREAM_CLIENT_ASYNC_CONNECT
                    );
                    if (is_resource($connection)) {
                        stream_set_blocking($connection, false);
                        $pending[(int) $connection] = ['ip' => $ip, 'stream' => $connection];
                    }
                }
                $deadline = microtime(true) + $timeout;
                while ($pending && microtime(true) < $deadline) {
                    if ($tick !== null) $tick();
                    $write = array_column($pending, 'stream');
                    $read = [];
                    $except = $write;
                    $remainingUs = max(0, (int) (($deadline - microtime(true)) * 1000000));
                    $ready = @stream_select($read, $write, $except, 0, $remainingUs);
                    if ($ready === false) break;
                    if ($ready === 0) continue;
                    foreach (array_merge($write, $except) as $stream) {
                        $key = (int) $stream;
                        if (!isset($pending[$key])) continue;
                        if (function_exists('socket_import_stream')) {
                            $socket = @socket_import_stream($stream);
                            $connected = $socket !== false
                                && @socket_get_option($socket, SOL_SOCKET, SO_ERROR) === 0;
                        } else {
                            $connected = @stream_socket_get_name($stream, true) !== false;
                        }
                        if ($connected) $reachable[$pending[$key]['ip']] = true;
                        fclose($stream);
                        unset($pending[$key]);
                    }
                }
            } finally {
                // Auch bei stream_select()-Fehler keine offenen TCP-Sockets.
                foreach ($pending as $item) {
                    if (is_resource($item['stream'])) fclose($item['stream']);
                }
            }
            // Kurze Entlastung für Telnet-/Terminal-Server.
            usleep(75000);
        }
    }
    return $reachable;
}

/** Entfernt nur IPs, deren konfigurierter TCP-Port zweimal nicht erreichbar war. */
function rackFilterDiscoveryPlans(array $primary, array $retries, array $scanOnlyIps, array $defaults = []): array
{
    if (!$scanOnlyIps) return [$primary, $retries, 0];
    $targets = [];
    foreach ($primary as $plan) {
        if (isset($scanOnlyIps[$plan['ip']])) {
            $targets[$plan['ip']] = rackEndpointParts($plan['ip'])[1];
        }
    }
    $reachable = rackProbeUnknownIps($targets);
    $primary = array_values(array_filter($primary, static fn(array $plan): bool =>
        !isset($scanOnlyIps[$plan['ip']]) || isset($reachable[$plan['ip']])));
    foreach ($scanOnlyIps as $ip => $_) {
        if (!isset($reachable[$ip])) unset($retries[$ip]);
    }
    return [$primary, $retries, count($reachable)];
}

/**
 * Gruppiert Geräte mit kompatiblen globalen Zugangsdaten.
 * Die ausgewählten globalen Zugangsdaten werden an den bestehenden Python-Parser übergeben.
 * Mehrere Einträge mit identischem Username und unterschiedlichen Passwörtern werden getrennt ausgeführt.
 */
function rackCheckBatches(array $plans, array $defaults): array
{
    unset($defaults['commands']); // Legacy-Queue: Befehle kommen ausschließlich aus Python.
    $groups = [];
    foreach ($plans as $plan) {
        $assigned = false;
        foreach ($groups as &$group) {
            // Nur Geräte mit exakt derselben globalen Credential-Menge gruppieren.
            if ($plan['credentials'] !== $group['credentials']) {
                continue;
            }
            $group['devices'][$plan['ip']] = (object) $plan['options'];
            $assigned = true;
            break;
        }
        unset($group);
        if (!$assigned) {
            $groups[] = [
                'credentials' => $plan['credentials'],
                'devices' => [$plan['ip'] => (object) $plan['options']],
            ];
        }
    }

    $batches = [];
    foreach ($groups as $group) {
        $credentials = [];
        foreach ($group['credentials'] as $username => $entry) {
            $credentials[] = is_array($entry)
                ? ['username' => (string) $username, 'password' => $entry['password'], 'id' => $entry['id'] ?? null]
                : ['username' => (string) $username, 'password' => $entry];
        }
        $batches[] = [
            'credentials' => $credentials,
            'defaults' => $defaults,
            'devices' => array_map(static function ($key, $options): object {
                [$address, $port] = rackEndpointParts($key);
                $options = (array) $options;
                unset($options['commands']);
                $options['port'] = $port;
                return (object) [$address => (object) $options];
            }, array_keys($group['devices']), array_values($group['devices'])),
        ];
    }
    return $batches;
}

/** Führt alle zu einem Rack gehörenden JSON-Pakete mit dem bestehenden main.py aus. */
/** Bei abgewiesenem oder unbekanntem Login-Dialog weitere Passwörter probieren. */
function rackCanRetryCredential(mixed $result): bool
{
    if (!is_array($result)) return false;
    $status = $result['status'] ?? null;
    if (is_array($status)) $status = $status[0] ?? null;
    if ($status === 'authentication_failed') return true;
    if ($status !== 'error') return false;
    foreach ($result['issues'] ?? [] as $issue) {
        if (is_array($issue) && in_array($issue['code'] ?? '',
            ['unverified_telnet_session', 'enable_secret_rejected'], true)) return true;
    }
    return false;
}

function runRackPlans(array $defaults, array $primary, array $retries, int $timeoutSeconds = 360): array
{
    $results = [];
    foreach (rackCheckBatches($primary, $defaults) as $config) {
        $results = array_replace($results, executeRackCheck($config, $timeoutSeconds));
    }
    // Bei einem Gerät mit mehreren Kennwörtern desselben Benutzers weitere
    // Kennwörter nur dann prüfen, wenn die bisherigen nicht akzeptiert wurden.
    $round = 0;
    do {
        $retryPlans = [];
        $hasMore = false;
        foreach ($retries as $ip => $options) {
            if (isset($options[$round])) {
                $hasMore = true;
                if (rackCanRetryCredential($results[$ip] ?? null)) {
                    $retryPlans[] = $options[$round];
                }
            }
        }
        if ($retryPlans) {
            foreach (rackCheckBatches($retryPlans, $defaults) as $config) {
                $results = array_replace($results, executeRackCheck($config, $timeoutSeconds));
            }
        }
        ++$round;
    } while ($hasMore);
    return $results;
}

/** Nur vordefinierte, nicht-sensitive Python-Diagnosen im Browser ausgeben. */
function rackPythonFailureHint(string $stderr): string
{
    if (preg_match('/ModuleNotFoundError:\s*No module named [\'\"]([a-zA-Z0-9_.]+)[\'\"]/', $stderr, $match)) {
        return 'Python-Modul ' . $match[1] . ' fehlt. Installiere es in python_scripts/.venv (oder im über NETLAB_PYTHON konfigurierten Interpreter).';
    }
    if (str_contains($stderr, 'ImportError:')) {
        return 'Python konnte ein Modul nicht importieren. Bitte die Python-Umgebung prüfen.';
    }
    if (str_contains($stderr, 'JSONDecodeError:') || str_contains($stderr, 'KeyError:')) {
        return 'Python konnte die JSON-Konfiguration nicht verarbeiten. Prüfe die erwarteten Felder.';
    }
    if (str_contains($stderr, 'PermissionError:')) {
        return 'Python hat keine ausreichenden Dateiberechtigungen.';
    }
    if (str_contains($stderr, "can't open file")) {
        return 'Die Python-Datei main.py ist im Projektverzeichnis nicht erreichbar.';
    }
    return 'Bitte die Python-Umgebung und das Webserver-Fehlerlog prüfen.';
}

/** Startet ausschließlich das fest hinterlegte Python-Skript, ohne Shell oder Benutzereingaben als Argumente. */
function executeRackCheck(array $config, int $timeoutSeconds = 360, ?callable $tick = null): array
{
    if (!function_exists('proc_open')) {
        throw new RuntimeException('PHP darf keine Prozesse starten (proc_open deaktiviert).');
    }
    // Erneute Prüfung auch bei alten, bereits gespeicherten Queue-Aufträgen.
    $devices = $config['devices'] ?? null;
    if (!is_array($devices) || !$devices) throw new RuntimeException('Keine gültigen Prüfziele.');
    $entries = array_is_list($devices) ? $devices : array_map(static fn($key, $value) => [$key => $value], array_keys($devices), array_values($devices));
    foreach ($entries as $entry) {
        $entry = (array) $entry;
        if (count($entry) !== 1) throw new RuntimeException('Ungültiger Geräteeintrag.');
        netlabRequireAllowedIp((string) array_key_first($entry));
    }
    $payload = json_encode($config, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    $scriptDir = ProjectPaths::pythonScripts();
    $script = $scriptDir . '/main.py';

    // PHP aktiviert virtuelle Umgebungen nicht automatisch. Den Python-Interpreter
    // der .venv direkt verwenden; NETLAB_PYTHON kann ihn bei Bedarf überschreiben.
    $configuredPython = trim((string) (getenv('NETLAB_PYTHON') ?: ''));
    $python = $configuredPython !== ''
        ? $configuredPython
        : $scriptDir . (DIRECTORY_SEPARATOR === '\\' ? '/.venv/Scripts/python.exe' : '/.venv/bin/python');

    if (!is_file($script)) {
        throw new RuntimeException('Das Python-Skript python_scripts/main.py wurde nicht gefunden.');
    }
    // Für einen explizit konfigurierten Befehlsnamen (z. B. python3) ist PATH erlaubt.
    // Bei einem absoluten/relativen Pfad hingegen Fehler frühzeitig melden.
    if (str_contains($python, '/') || str_contains($python, '\\')) {
        if (!is_file($python)) {
            throw new RuntimeException($configuredPython !== ''
                ? 'Der über NETLAB_PYTHON konfigurierte Python-Interpreter wurde nicht gefunden.'
                : 'Python-Umgebung fehlt: python_scripts/.venv/bin/python (Windows: .venv/Scripts/python.exe).');
        }
        if (!is_executable($python)) {
            throw new RuntimeException('Der Python-Interpreter ist für den Webserver-Benutzer nicht ausführbar. Bitte Dateirechte prüfen.');
        }
    }
    $process = @proc_open([$python, $script], [
        0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
    ], $pipes, dirname($script), null, ['bypass_shell' => true]);
    if (!is_resource($process)) {
        throw new RuntimeException('Python konnte nicht gestartet werden.');
    }
    $finished = false;
    try {
        // fwrite() darf weniger Bytes zurückgeben als angefordert. Bei vielen
        // Discovery-Zielen sonst beschädigte JSON-Eingaben statt voller Scans.
        $payloadLength = strlen($payload);
        $offset = 0;
        while ($offset < $payloadLength) {
            $written = fwrite($pipes[0], substr($payload, $offset));
            if ($written === false || $written === 0) {
                throw new RuntimeException('Python-Konfiguration konnte nicht vollständig übertragen werden.');
            }
            $offset += $written;
        }
        fclose($pipes[0]);
        unset($pipes[0]);
        foreach ($pipes as $pipe) {
            stream_set_blocking($pipe, false);
        }
        $output = ['', ''];
        $start = microtime(true);
        while ($pipes) {
            if ($tick !== null) $tick();
            if (microtime(true) - $start > $timeoutSeconds) {
                throw new RuntimeException('Python-Check nach ' . $timeoutSeconds . ' Sekunden abgebrochen.');
            }
            $ready = array_values($pipes);
            $write = $except = [];
            $available = @stream_select($ready, $write, $except, 1);
            if ($available === false) {
                throw new RuntimeException('Python-Ausgabe konnte nicht gelesen werden.');
            }
            foreach ($ready as $stream) {
                $chunk = stream_get_contents($stream);
                $key = isset($pipes[1]) && $stream === $pipes[1] ? 0 : 1;
                $output[$key] .= $chunk;
                if (strlen($output[$key]) > ($key === 0 ? 6_000_000 : 100_000)) {
                    throw new RuntimeException('Python-Ausgabe ist zu groß.');
                }
                if (feof($stream)) {
                    fclose($stream);
                    unset($pipes[$key === 0 ? 1 : 2]);
                }
            }
        }
        $exitCode = proc_close($process);
        $finished = true;
        if (trim($output[1]) !== '') {
            // Auch bei Exit-Code 0 können einzelne Geräte/Befehle scheitern.
            // Tracebacks ausschließlich im Webserver-Log, nie im HTML anzeigen.
            $safeLog = $output[1];
            $secrets = [];
            foreach ($config['defaults']['enable_secrets'] ?? [] as $secret) {
                if (is_string($secret) && $secret !== '') $secrets[$secret] = true;
            }
            foreach ($config['credentials'] ?? [] as $row) {
                if (is_array($row)) {
                    foreach (['password', 'enable_secret'] as $key) {
                        if (is_string($row[$key] ?? null) && $row[$key] !== '') {
                            $secrets[$row[$key]] = true;
                        }
                    }
                }
            }
            $passwords = array_keys($secrets);
            usort($passwords, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
            foreach ($passwords as $secret) {
                $safeLog = str_replace($secret, '[Passwort verborgen]', $safeLog);
            }
            error_log('NetLab-Check Python-Diagnose: ' . substr($safeLog, 0, 9000));
        }
        if ($exitCode !== 0) {
            // Stderr kann Passwörter enthalten und darf weder ins HTML noch ungefiltert ins Log.
            $hint = rackPythonFailureHint($output[1]);
            error_log('NetLab-Check: Python Exit-Code ' . $exitCode . '; ' . $hint);
            throw new RuntimeException('Python-Check fehlgeschlagen (Exit-Code ' . $exitCode . '): ' . $hint);
        }
        $result = json_decode($output[0], true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($result)) {
            throw new RuntimeException('Das Python-Skript hat kein gültiges Ergebnis-Objekt geliefert.');
        }
        return $result;
    } finally {
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) fclose($pipe);
        }
        if (!$finished) {
            proc_terminate($process);
            proc_close($process);
        }
    }
}

/** Begrenzt und maskiert extern gelieferte Texte vor ihrer Speicherung. */
