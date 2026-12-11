<?php
declare(strict_types=1);

/** Explicit allowlist: no credentials, secrets, notes, raw logs or incident rows. */
function writeDeviceCsv($out, array $devices, array $issues): void
{
    $fields = [
        'id' => 'Geräte-ID', 'hostname' => 'Hostname', 'discovered_hostname' => 'Erkannter Hostname',
        'device_type' => 'Geräteklasse', 'model' => 'Modell', 'management_ip' => 'Management-IP',
        'management_port' => 'Management-Port', 'rack_position' => 'Rack',
        'serial_number' => 'Seriennummer', 'firmware' => 'Firmware', 'os_family' => 'Betriebssystem',
        'uptime' => 'Laufzeit', 'software_image' => 'System-Image', 'software_feature_set' => 'IOS Feature Set (Image)',
        'license_name' => 'Lizenz', 'license_type' => 'Lizenzart', 'license_state' => 'Lizenzstatus',
        'license_validity' => 'Lizenzgültigkeit', 'first_seen' => 'Erstmals erfasst (UTC)',
        'last_discovered_at' => 'Letzte Inventarisierung (UTC)', 'last_checked_at' => 'Letzter Check (UTC)',
        'removed_at' => 'Archiviert am (UTC)', 'status' => 'Gerätestatus', 'can_config' => 'Konfigurierbar (CLI)',
        'hardware_problem' => 'Hardwareproblem', 'check_excluded' => 'Von Prüfung ausgeschlossen',
    ];
    // UTF-8 BOM and semicolon delimiter for German-language Excel installations.
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, array_values($fields), ';', '"', '', "\r\n");
    foreach ($devices as $device) {
        $data = array_merge($device, deviceAssessment($device, $issues));
        $data['status'] = statusLabel($data['status']);
        $data['rack_position'] = rackDisplayName($data['rack_position'] ?? null);
        foreach (['can_config', 'hardware_problem', 'check_excluded'] as $key) {
            $data[$key] = !empty($data[$key]) ? 'Ja' : 'Nein';
        }
        $row = [];
        foreach ($fields as $key => $label) {
            $value = (string) ($data[$key] ?? '');
            // Avoid spreadsheet formula injection, including leading whitespace.
            if (preg_match('/^[\x00-\x20]*[=+\-@]|^[\t\r\n]/', $value)) $value = "'" . $value;
            $row[] = $value;
        }
        fputcsv($out, $row, ';', '"', '', "\r\n");
    }
}
