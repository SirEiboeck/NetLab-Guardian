<?php
declare(strict_types=1);

require_once __DIR__ . '/../Support/DeviceEndpoint.php';

/** Platzhalter für ältere JSON-Konfigurationen. */
const RACK_DB_PASSWORD = '[aus Datenbank]';

/** Editierbares JSON für Administratoren, mit tatsächlichen Zugangsdaten. */
function rackEditableConfig(int $rack, array $rackDevices, array $credentialRows): array
{
    $ips = [];
    usort($rackDevices, 'rackCompareDevices');
    foreach ($rackDevices as $device) {
        $ip = trim((string) $device['management_ip']);
        if (filter_var($ip, FILTER_VALIDATE_IP)) {
            $port = (int) ($device['management_port'] ?? 23);
            $ips[] = (object) [$ip => $port === 23 ? new stdClass() : (object) ['port' => $port]];
        }
    }
    return [
        'credentials' => array_map(static fn(array $row): array => [
            'username' => (string) $row['username'],
            'password' => (string) ($row['pwd'] ?? ''),
        ], $credentialRows),
        // Der IP-Scan verwendet standardmäßig das zum Rack gehörende /24.
        // Diese Adressbereiche können vor jedem Lauf im JSON geändert werden.
        'discover' => [
            'ranges' => [['start' => "10.78.$rack.1", 'end' => "10.78.$rack.254"]],
        ],
        'defaults' => [
            'port' => 23,
            'device_type' => 'cisco_ios_telnet',
        ],
        'devices' => $ips,
    ];
}

/**
 * Normalisiert die neue Liste von Einzel-IP-Objekten sowie alte IP-Maps.
 * Intern ist IP plus Port der eindeutige Schlüssel.
 */
function rackNormalizeDeviceOptions(mixed $devices, int $defaultPort = 23): array
{
    if (!is_array($devices) && !$devices instanceof stdClass) {
        throw new RuntimeException('devices muss eine JSON-Liste oder ein JSON-Objekt sein.');
    }
    $entries = (array) $devices;
    if (!array_is_list($entries)) {
        $entries = array_map(static fn($ip, $options) => [$ip => $options], array_keys($entries), array_values($entries));
    }
    $normalized = [];
    foreach ($entries as $entry) {
        if (!is_array($entry) && !$entry instanceof stdClass) throw new RuntimeException('Ungültiger devices-Eintrag.');
        $entry = (array) $entry;
        if (count($entry) !== 1) throw new RuntimeException('Jeder devices-Eintrag benötigt genau eine IP.');
        $ip = array_key_first($entry);
        if (!filter_var($ip, FILTER_VALIDATE_IP)) throw new RuntimeException('Ungültige IP unter devices.');
        $options = $entry[$ip];
        if ($options instanceof stdClass) $options = (array) $options;
        $options = validCheckOptions($options, true);
        $port = $options['port'] ?? $defaultPort;
        $key = rackEndpoint($ip, $port);
        if (isset($normalized[$key])) throw new RuntimeException('Doppeltes Prüfziel: ' . $key);
        $normalized[$key] = $options;
    }
    return $normalized;
}

/** Nur die vom Check-Skript unterstützten JSON-Attribute erlauben. */
function validCheckOptions(mixed $options, bool $partial = false): array
{
    if (!is_array($options)) {
        throw new RuntimeException('Die Einstellungen müssen ein JSON-Objekt sein.');
    }
    if (array_key_exists('Port', $options)) {
        if (array_key_exists('port', $options)) throw new RuntimeException('port und Port nicht gleichzeitig angeben.');
        $options['port'] = $options['Port'];
        unset($options['Port']);
    }
    // Alte JSONs bleiben lesbar, können aber keine CLI-Befehle mehr auswählen.
    unset($options['commands']);
    foreach (array_keys($options) as $key) {
        if (!in_array($key, ['port', 'device_type'], true)) {
            throw new RuntimeException('Unbekanntes JSON-Attribut: ' . (string) $key);
        }
    }
    if (!$partial && count($options) !== 2) {
        throw new RuntimeException('Unter defaults sind port und device_type erforderlich.');
    }
    if (array_key_exists('port', $options) && (!is_int($options['port']) || $options['port'] < 1 || $options['port'] > 65535)) {
        throw new RuntimeException('port muss eine Zahl zwischen 1 und 65535 sein.');
    }
    if (array_key_exists('device_type', $options) && (!is_string($options['device_type']) || !preg_match('/^[a-zA-Z0-9_]{3,64}$/D', $options['device_type']))) {
        throw new RuntimeException('device_type enthält ungültige Zeichen.');
    }
    return $options;
}

/**
 * Wandelt discover.ranges/exclude aus dem vorhandenen JSON-Format in IPv4-Ziele um.
 * Die obere Grenze verhindert versehentliche riesige Netzwerkscans.
 * Ausschlüsse gelten ausschließlich für den IP-Scan, nicht für explizite devices.
 */
function rackDiscoveryTargets(mixed $discover): array
{
    if ($discover === null) return [];
    if (!is_array($discover) || array_diff(array_keys($discover), ['ranges', 'exclude']) ||
        !isset($discover['ranges']) || !is_array($discover['ranges']) || !array_is_list($discover['ranges'])) {
        throw new RuntimeException('discover benötigt ranges als Liste; exclude ist optional.');
    }
    $parseRanges = static function (mixed $ranges, string $field): array {
        if (!is_array($ranges) || !array_is_list($ranges) || count($ranges) > 64) {
            throw new RuntimeException("discover.$field muss eine Liste mit höchstens 64 Bereichen sein.");
        }
        $parsed = [];
        foreach ($ranges as $range) {
            if (!is_array($range) || count($range) !== 2 ||
                array_diff(array_keys($range), ['start', 'end']) ||
                !isset($range['start'], $range['end']) ||
                !is_string($range['start']) || !is_string($range['end']) ||
                !filter_var($range['start'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ||
                !filter_var($range['end'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                throw new RuntimeException("discover.$field: Jeder Bereich benötigt start und end als gültige IPv4-Adressen.");
            }
            $start = (int) sprintf('%u', ip2long($range['start']));
            $end = (int) sprintf('%u', ip2long($range['end']));
            if ($end < $start) {
                throw new RuntimeException("discover.$field: start darf nicht größer als end sein.");
            }
            $parsed[] = [$start, $end];
        }
        return $parsed;
    };
    $ranges = $parseRanges($discover['ranges'], 'ranges');
    $excluded = $parseRanges($discover['exclude'] ?? [], 'exclude');
    $targets = [];
    foreach ($ranges as [$start, $end]) {
        if ($end - $start + 1 > 2048) {
            throw new RuntimeException('Ein einzelner IP-Bereich darf höchstens 2048 Adressen enthalten.');
        }
        for ($ip = $start; $ip <= $end; ++$ip) {
            $ignored = false;
            foreach ($excluded as [$excludeStart, $excludeEnd]) {
                if ($ip >= $excludeStart && $ip <= $excludeEnd) {
                    $ignored = true;
                    break;
                }
            }
            if (!$ignored) {
                netlabRequireAllowedIp(long2ip($ip));
                $targets[long2ip($ip)] = true;
                if (count($targets) > 2048) {
                    throw new RuntimeException('Der IP-Scan darf insgesamt höchstens 2048 Adressen umfassen.');
                }
            }
        }
    }
    return $targets;
}

/**
 * Erstellt Prüfpläne für Rack-Geräte und zusätzliche IPs aus discover.ranges.
 * Standardzugangsdaten stammen aus SQLite; der Admin-Editor zeigt Klartext.
 * Alle Geräte verwenden denselben globalen Credential-Pool.
 * Mehrere Passwörter je Benutzer werden über getrennte Versuche getestet.
 */
function rackExecutionPlans(DBInternalAPI $db, array $rackDevices, array $settings, bool $includeScan = true): array
{
    if (!is_array($settings) || array_diff(array_keys($settings), ['credentials', 'defaults', 'devices', 'discover']) ||
        !isset($settings['devices']) || !is_array($settings['devices'])) {
        throw new RuntimeException('Das JSON benötigt devices; defaults, credentials und discover sind optional.');
    }
    $defaults = array_replace(['port' => 23, 'device_type' => 'cisco_ios_telnet'], validCheckOptions($settings['defaults'] ?? [], true));
    $known = [];
    foreach ($rackDevices as $device) {
        $ip = trim((string) $device['management_ip']);
        if (filter_var($ip, FILTER_VALIDATE_IP)) {
            $key = rackDeviceEndpoint($device);
            if (isset($known[$key])) throw new RuntimeException('Doppelter Management-Endpunkt: ' . $key);
            $known[$key] = $device;
        }
    }

    // Globale DB-Credentials gelten für alle Geräte.
    $credentialRows = $db->all('credential', [], 10000);
    $enableSecretRows = $db->all('enable_secret', [], 10000);
    $credentialsById = [];
    foreach ($credentialRows as $row) {
        $credentialsById[(int) $row['id']] = $row;
    }
    if (array_key_exists('credentials', $settings)) {
        $entries = $settings['credentials'];
        if (!is_array($entries) || !array_is_list($entries) || count($entries) > 10000) {
            throw new RuntimeException('credentials muss eine JSON-Liste sein.');
        }
    } else {
        $entries = array_map(static fn(array $row): array => [
            'id' => (int) $row['id'],
            'username' => (string) $row['username'],
            'password' => RACK_DB_PASSWORD,
        ], $credentialRows);
    }

    // IDs dienen zum Nachladen der gespeicherten Passwörter aus SQLite.
    // Ein Eintrag ohne ID ist ein temporäres JSON-Credential.
    $effectiveCredentials = [];
    foreach ($entries as $credential) {
        if (!is_array($credential) || array_diff(array_keys($credential), ['id', 'username', 'password', 'enable_secret']) ||
            !isset($credential['username'], $credential['password']) ||
            !is_string($credential['username']) || !is_string($credential['password'])) {
            throw new RuntimeException('Jedes Credential benötigt username und password (optional: id).');
        }
        $id = $credential['id'] ?? null;
        if ($id !== null && (!is_int($id) || !isset($credentialsById[$id]))) {
            throw new RuntimeException('Ungültige Credential-id in der JSON-Konfiguration.');
        }
        // Eine Credential-ID referenziert das aktuelle gespeicherte Paar.
        // Rack-JSONs können einen alten Benutzernamen als Anzeige-Cache
        // enthalten. Nach dem Bearbeiten muss trotzdem die neue DB-Version
        // gelten, andernfalls entsteht ein falscher Login-Fehler.
        $username = $id !== null
            ? (string) $credentialsById[$id]['username']
            : trim($credential['username']);
        $password = $credential['password'];
        // Nur für alte benutzerdefinierte Rack-JSONs noch unterstützt.
        // Normalerweise kommen Enable-Secrets ausschließlich aus der eigenen Tabelle.
        $enableSecret = $credential['enable_secret'] ?? '';
        if (!is_string($enableSecret)) {
            throw new RuntimeException('enable_secret muss ein Text sein.');
        }
        if (strlen($username) > 128 || preg_match('/[\x00-\x1f\x7f]/', $username) ||
            strlen($password) > 1024 || preg_match('/[\x00-\x1f\x7f]/', $password) ||
            strlen($enableSecret) > 1024 || preg_match('/[\x00-\x1f\x7f]/', $enableSecret)) {
            throw new RuntimeException('Credential enthält einen ungültigen Benutzernamen oder ein ungültiges Passwort.');
        }
        if ($id !== null) {
            // Vorhandene IDs immer gegen die aktuelle DB auflösen: Passwort-
            // Änderungen wirken ohne manuelles Rack-JSON-Nachpflegen.
            $password = (string) $credentialsById[$id]['pwd'];
        } elseif ($password === RACK_DB_PASSWORD) {
            throw new RuntimeException('Für [aus Datenbank] ist eine gültige Credential-id erforderlich.');
        }
        // Klartext-Einträge aus dem Editor weiterhin gespeicherten Credentials zuordnen.
        if ($id === null) {
            foreach ($credentialRows as $row) {
                if ($row['username'] === $username && $row['pwd'] === $password) { $id = (int) $row['id']; break; }
            }
        }
        $effectiveCredentials[] = ['id' => $id, 'username' => $username, 'password' => $password, 'enable_secret' => $enableSecret];
    }
    if (!$effectiveCredentials) {
        // Für Unterrichtsgeräte mit `line vty ... no login` ist kein
        // Benutzer-/Passwortpaar erforderlich. Andere Geräte liefern bei
        // diesem leeren Versuch einen regulären Zugangshinweis.
        $effectiveCredentials[] = ['id' => null, 'username' => '',
            'password' => '', 'enable_secret' => ''];
    }

    // Zuerst echte Passwörter probieren: ein vollständig leeres Paar ist für
    // offene Schullabor-VTYs nützlich, blockiert bei geschützter Telnet-CLI
    // aber unter Umständen schon den ersten Loginversuch. Netmiko erkennt
    // offene EXEC-Prompts auch mit einem nicht-leeren Testpaar.
    $credentialsWithPassword = [];
    $credentialsWithoutPassword = [];
    foreach ($effectiveCredentials as $credential) {
        if ($credential['password'] === '') {
            $credentialsWithoutPassword[] = $credential;
        } else {
            $credentialsWithPassword[] = $credential;
        }
    }
    $effectiveCredentials = array_merge($credentialsWithPassword, $credentialsWithoutPassword);

    // Alle für den Rack-Scan ausgewählten Secrets müssen in JEDEM Python-Batch
    // vorliegen. Sonst verschwinden die Enable-Passwörter beim Aufteilen nach
    // Benutzername/Passwort und der Scanner meldet falsche Privilegienfehler.
    // Explizite Enable-Secrets werden vor Passwort-Fallbacks ausprobiert.
    $enableCandidates = [];
    foreach ($enableSecretRows as $row) {
        $secret = (string) $row['secret'];
        if (!in_array($secret, $enableCandidates, true)) $enableCandidates[] = $secret;
    }
    // Kompatibilität: Ein altes manuell bearbeitetes Rack-JSON kann noch
    // explizite enable_secret-Werte enthalten. NICHT automatisch aus Login-
    // Passwörtern Enable-Secrets erzeugen: Das sind zwei getrennte Pools.
    foreach ($effectiveCredentials as $credential) {
        $secret = $credential['enable_secret'];
        if ($secret !== '' && !in_array($secret, $enableCandidates, true)) {
            $enableCandidates[] = $secret;
        }
    }
    // Limit nicht still abschneiden: sonst bleiben gespeicherte Werte ohne
    // erkennbare Ursache ungetestet.
    if (count($enableCandidates) > 24) {
        throw new RuntimeException('Maximal 24 Enable-Secrets pro Scan möglich. Bitte Einträge reduzieren.');
    }
    $defaults['enable_secrets'] = $enableCandidates;

    // Der normale Prüf-Button berücksichtigt discover.ranges ausdrücklich NICHT.
    $scanTargets = $includeScan ? rackDiscoveryTargets($settings['discover'] ?? null) : [];
    // Auch ein Gerät in einem anderen Rack zählt als bereits inventarisiert,
    // falls ein Administrator dessen IP-Bereich explizit zum Scan hinzufügt.
    $knownGlobally = [];
    foreach ($db->all('device', ['removed_at' => null], 10000) as $device) {
        $ip = trim((string) $device['management_ip']);
        if (filter_var($ip, FILTER_VALIDATE_IP)) {
            $key = rackDeviceEndpoint($device);
            if (isset($knownGlobally[$key])) throw new RuntimeException('Mehrere aktive Geräte haben denselben Management-Endpunkt: ' . $key);
            $knownGlobally[$key] = $device;
        }
    }
    // Dauerhafte Ausschlüsse sind verbindlich – auch bei manuell bearbeitetem JSON
    // und bei bekannten Geräten aus einem anderen Rack innerhalb eines Scanbereichs.
    $excludedDevices = [];
    foreach ($rackDevices as $device) {
        if ((int) ($device['check_excluded'] ?? 0) === 1) {
            $excludedDevices[(int) $device['id']] = true;
        }
    }
    $scanOnlyIps = [];
    $targetOptions = [];
    foreach (rackNormalizeDeviceOptions($settings['devices'], $defaults['port']) as $key => $options) {
        // Explizite neue Endpunkte sind auch beim normalen Prüfen erlaubt.
        // Geräte eines anderen Racks nicht versehentlich übernehmen.
        if (isset($knownGlobally[$key]) && !isset($known[$key])) {
            if ((int) ($knownGlobally[$key]['check_excluded'] ?? 0) === 1) continue;
            throw new RuntimeException('Prüfziel gehört bereits zu einem anderen Rack: ' . $key);
        }
        if ((int) ($known[$key]['check_excluded'] ?? 0) === 1) continue;
        netlabRequireAllowedIp(rackEndpointParts($key)[0]);
        $targetOptions[$key] = $options;
        if (!isset($knownGlobally[$key])) $scanOnlyIps[$key] = true;
    }
    foreach ($scanTargets as $ip => $_) {
        $key = rackEndpoint($ip, $defaults['port']);
        if (isset($knownGlobally[$key]) && (int) ($knownGlobally[$key]['check_excluded'] ?? 0) === 1) {
            $excludedDevices[(int) $knownGlobally[$key]['id']] = true;
            continue;
        }
        if (!isset($targetOptions[$key])) $targetOptions[$key] = [];
        if (!isset($knownGlobally[$key])) $scanOnlyIps[$key] = true;
    }

    // Queue-Payload wird erst später serialisiert. Bereits hier die maximale
    // Anzahl der Plan-Kombinationen begrenzen, bevor große Arrays entstehen.
    if (count($targetOptions) > 2048 || count($targetOptions) * count($effectiveCredentials) > 50000) {
        throw new RuntimeException('Zu viele Kombinationen aus Prüfziel und Credential. Bitte den Auftrag aufteilen.');
    }
    $primary = [];
    $retries = [];
    $skipped = 0;
    foreach ($targetOptions as $ip => $options) {
        $byUsername = [];
        foreach ($effectiveCredentials as $credential) {
            $username = $credential['username'];
            $entry = ['password' => $credential['password'], 'id' => $credential['id']];
            if (!isset($byUsername[$username]) || !in_array($entry, $byUsername[$username], true)) {
                $byUsername[$username][] = $entry;
            }
        }
        if (!$byUsername) {
            // Im Schullabor ist ein Telnet-Zugang ohne Passwort zulässig.
            // Ein leeres Versuchspaar erkennt no-login-VTY, offene CLI oder
            // einen echten Login-Fehler, ohne Zugangsdaten zu erfinden.
            $byUsername[''] = [['password' => '']];
        }
        // Gleiche Benutzernamen mit mehreren Passwörtern werden nacheinander probiert.
        $selected = [];
        foreach ($byUsername as $username => $passwords) {
            $selected[$username] = $passwords[0];
            for ($i = 1, $n = count($passwords); $i < $n; ++$i) {
                $retries[$ip][] = [
                    'ip' => $ip, 'options' => $options,
                    'credentials' => [$username => $passwords[$i]],
                ];
            }
        }
        $primary[] = ['ip' => $ip, 'options' => $options, 'credentials' => $selected];
    }
    if (!$primary && !$scanTargets && !$excludedDevices) {
        throw new RuntimeException('Keine Prüfziele gefunden. Bitte Management-IPs hinterlegen oder den IP-Scan starten.');
    }
    return [$defaults, $primary, $retries, $skipped, $scanOnlyIps, count($scanTargets), count($excludedDevices)];
}

/**
 * Schneller TCP-Vortest für noch nicht inventarisierte IPs aus discover.
 * Die Verbindung verwendet den konfigurierten Management-Port.
 * 96 parallele, nicht blockierende Verbindungen verhindern, dass ein /24 mit
 * überwiegend unbelegten Adressen minutenlange Netmiko-Timeouts verursacht.
 * Bekannte Geräte werden NICHT vorgefiltert: Dort sind Verbindungsfehler relevant.
 * Ein negativer Porttest bedeutet nur: derzeit kein erreichbarer Telnet-Dienst.
 */
