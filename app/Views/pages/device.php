<?php require __DIR__ . '/../layout/top.php'; ?>
<?php
[$oldRack, $oldUnit] = rackScanPosition($edit['rack_position'] ?? null);
$rackSelected = array_key_exists('rack', $edit) ? (string) $edit['rack'] : (string) ($oldRack ?? '');
$unitSelected = array_key_exists('unit', $edit) ? (string) $edit['unit'] : (string) ($oldUnit ?? '');
$editing = !$archived && ($isNew || ($error !== '' && (string) ($_POST['action'] ?? '') === 'save_device') || (string) ($_GET['edit'] ?? '') === '1');
$values = [
    'Hostname' => ['hostname', 80],
    'Geräteklasse' => ['device_type', 80],
    'Modell' => ['model', 120],
    'Management-IP' => ['management_ip', 45],
    'Management-Port' => ['management_port', 5],
    'Seriennummer' => ['serial_number', 120],
    'Firmware' => ['firmware', 120],
];
?>
<main class="workspace detail-workspace">
    <div class="section-top page-title-row">
        <div>
            <a class="back-link" href="<?= h($backTarget) ?>">← Geräte</a>
            <h1><?= $isNew ? 'Gerät hinzufügen' : h($device['hostname'] ?: 'Gerät ' . $id) ?></h1>
        </div>
        <div class="device-title-actions">
            <?php if (!$isNew): ?>
                <span class="pill <?= pillClass($status) ?>"><?= h(statusLabel($status)) ?></span>
                <?php if ($assessment['hardware_problem'] && $status !== 'warning'): ?><span class="pill amber-pill">Hardwareproblem</span><?php endif; ?>
                <span class="pill <?= $assessment['can_config'] ? 'green-pill' : 'neutral-pill' ?>"><?= $assessment['can_config'] ? 'Konfigurierbar (CLI)' : 'Konfigurierbarkeit nicht bestätigt' ?></span>
            <?php endif; ?>
            <?php if (!$archived && isAdmin() && !$isNew): ?>
                <a class="button outline device-edit-toggle" href="<?= h($devicePageUrl) ?><?= $editing ? '' : '&amp;edit=1' ?>"
                   data-device-edit-toggle aria-controls="device-data-form" aria-expanded="<?= $editing ? 'true' : 'false' ?>">
                    <?= $editing ? 'Bearbeitung beenden' : 'Bearbeiten' ?>
                </a>
            <?php endif; ?>
        </div>
    </div>
    <?php if ($archived): ?><p class="notice" role="status">Archiviertes Gerät – entfernt am <?= h(rackIncidentDate($device['removed_at'])) ?>. Die Daten und Incidents sind weiterhin als Historie verfügbar.</p><?php endif; ?>
    <?php if ($flash): ?><p class="notice success" role="status"><?= h($flash) ?></p><?php endif; ?>
    <?php if ($error): ?><p class="notice error" role="alert"><?= h($error) ?></p><?php endif; ?>

    <section class="panel device-detail-panel" aria-labelledby="device-info-heading">
        <div class="section-top"><h2 id="device-info-heading">Gerätedaten</h2></div>
        <?php if (!$archived && isAdmin()): ?>
        <form id="device-data-form" class="device-form <?= $editing ? 'is-editing' : '' ?>"
              method="post" action="<?= h($devicePageUrl) ?>" data-device-editor>
            <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
            <input type="hidden" name="back" value="<?= h($backTarget) ?>">
            <input type="hidden" name="action" value="save_device">
        <?php endif; ?>
        <div class="table-scroll">
            <table class="device-attribute-table editable-device-table">
                <colgroup><col class="attribute-label-column"><col></colgroup>
                <tbody>
                <?php foreach ($values as $label => [$field, $max]):
                    $value = (string) ($edit[$field] ?? '');
                    $required = in_array($field, ['hostname', 'device_type'], true);
                ?>
                    <tr><th scope="row"><?= h($label) ?></th><td>
                        <div class="attribute-content" title="<?= h($value) ?>">
                            <span class="device-read-value"><?= h($value !== '' ? $value : '—') ?></span>
                            <?php if (!$archived && isAdmin()): ?><span class="device-editor">
                                <?php if ($field === 'device_type'): ?>
                                    <select id="field-device_type" name="device_type" aria-label="Geräteklasse"
                                            required <?= !$editing ? 'disabled' : '' ?>>
                                        <?php foreach (array_unique(['Unbekannt', 'Switch', 'Router', 'Sonstiges', $value]) as $option): ?>
                                            <option value="<?= h($option) ?>" <?= $value === $option ? 'selected' : '' ?>><?= h($option) ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                <?php else: ?>
                                    <input id="field-<?= h($field) ?>" name="<?= h($field) ?>" maxlength="<?= $max ?>"
                                           aria-label="<?= h($label) ?>" value="<?= h($value) ?>"
                                           <?= $required ? 'required' : '' ?> <?= !$editing ? 'disabled' : '' ?>>
                                <?php endif; ?>
                            </span><?php endif; ?>
                        </div>
                    </td></tr>
                <?php endforeach; ?>
                <?php if (!$isNew): ?>
                    <?php foreach ([
                        'Erkannter Hostname' => 'discovered_hostname',
                        'Betriebssystem' => 'os_family',
                        'Laufzeit' => 'uptime',
                        'System-Image' => 'software_image',
                        'IOS Feature Set (Image)' => 'software_feature_set',
                        'Lizenz' => 'license_name',
                        'Lizenzart' => 'license_type',
                        'Lizenzstatus' => 'license_state',
                        'Lizenzgültigkeit' => 'license_validity',
                    ] as $label => $field): ?>
                        <tr><th scope="row"><?= h($label) ?></th>
                            <td><span class="attribute-static-value"><?= h(($device[$field] ?? '') ?: (str_starts_with($field, 'license_') && !empty($device['software_feature_set']) ? 'Nicht separat ermittelt' : '—')) ?></span></td></tr>
                    <?php endforeach; ?>
                    <tr><th scope="row">Letzte Inventarisierung</th><td><span class="attribute-static-value"><?= h(rackIncidentDate($device['last_discovered_at'] ?? null)) ?></span></td></tr>
                <?php endif; ?>
                <?php if (!$isNew): ?>
                    <tr class="credential-attribution-row"><th scope="row">Zuletzt verwendete Zugangsdaten</th><td>
                        <?php if (($device['last_authentication_method'] ?? null) === 'no_login'): ?>
                            <span class="attribute-static-value">CLI-Zugang ohne Login-Dialog bestätigt.</span>
                        <?php elseif (($device['last_authentication_method'] ?? null) === 'username_only'): ?>
                            <span class="attribute-static-value">CLI-Zugang mit Benutzername, ohne Passwort bestätigt.</span>
                        <?php elseif (!$hasStoredLoginCredentials): ?>
                            <span class="attribute-static-value">Keine Login-Zugangsdaten gespeichert (passwortloser Zugriff möglich).</span>
                        <?php elseif (!$canViewDeviceCredentials): ?>
                            <span class="attribute-static-value">Zugangsdaten sind nur für Administratoren sichtbar.</span>
                        <?php elseif ($deviceCredentials): ?>
                            <?php if (($device['last_authentication_method'] ?? null) === 'vty_password_only'): ?>
                                <span class="attribute-static-value">VTY-Passwort bestätigt; Benutzername nicht geprüft.</span>
                            <?php endif; ?>
                            <div class="device-credential-list">
                                <?php foreach ($deviceCredentials as $credential): ?>
                                    <div class="device-credential-entry"><?= h((string) $credential['username']) ?>:<?= h((string) $credential['pwd']) ?>:<?= h($verifiedEnableSecret ?? '—') ?></div>
                                <?php endforeach; ?>
                            </div>
                        <?php else: ?>
                            <span class="attribute-static-value">Noch keine Anmeldung mit gespeicherten Zugangsdaten bestätigt (gegebenenfalls Zugang ohne Login-Dialog).</span>
                        <?php endif; ?>
                    </td></tr>
                <?php endif; ?>
                <tr><th scope="row">Rack / HE</th><td>
                    <div class="attribute-content" title="<?= h((string) ($edit['rack_position'] ?? '')) ?>">
                        <span class="device-read-value"><?= h(($edit['rack_position'] ?? '') ?: '—') ?></span>
                        <?php if (!$archived && isAdmin()): ?><span class="device-editor device-position-fields">
                            <label><span class="visually-hidden">Rack</span><select name="rack" aria-label="Rack" <?= !$editing ? 'disabled' : '' ?>><option value="">Kein Rack</option>
                                <?php foreach ([1, 2, 3] as $rack): ?><option value="<?= $rack ?>" <?= $rackSelected === (string) $rack ? 'selected' : '' ?>>Rack <?= $rack ?></option><?php endforeach; ?>
                            </select></label>
                            <label><span class="visually-hidden">Höheneinheit</span><select name="unit" aria-label="Höheneinheit" <?= !$editing ? 'disabled' : '' ?>><option value="">Ohne HE</option>
                                <?php for ($unit = 1; $unit <= 30; $unit++): ?><option value="<?= $unit ?>" <?= $unitSelected === (string) $unit ? 'selected' : '' ?>>HE <?= $unit ?></option><?php endfor; ?>
                            </select></label>
                        </span><?php endif; ?>
                    </div>
                </td></tr>
                <tr><th scope="row">Check</th><td>
                    <div class="attribute-content">
                        <span class="device-read-value"><?= (int) ($edit['check_excluded'] ?? 0) === 1 ? 'Ausgeschlossen' : 'Aktiv' ?></span>
                        <?php if (!$archived && isAdmin()): ?><span class="device-editor">
                            <select name="check_excluded" aria-label="Check-Status" <?= !$editing ? 'disabled' : '' ?>>
                                <option value="0" <?= (string) ($edit['check_excluded'] ?? '0') === '0' ? 'selected' : '' ?>>Aktiv</option>
                                <option value="1" <?= (string) ($edit['check_excluded'] ?? '0') === '1' ? 'selected' : '' ?>>Ausgeschlossen</option>
                            </select>
                        </span><?php endif; ?>
                    </div>
                </td></tr>
                <tr><th scope="row">Notizen</th><td>
                    <div class="attribute-content attribute-notes" title="<?= h((string) ($edit['notes'] ?? '')) ?>">
                        <span class="device-read-value"><?= nl2br(h(($edit['notes'] ?? '') ?: '—')) ?></span>
                        <?php if (!$archived && isAdmin()): ?><span class="device-editor">
                            <textarea name="notes" aria-label="Notizen" maxlength="4000" rows="2" <?= !$editing ? 'disabled' : '' ?>><?= h($edit['notes'] ?? '') ?></textarea>
                        </span><?php endif; ?>
                    </div>
                </td></tr>
                <?php if (!$isNew): ?>
                    <tr><th scope="row">Erstmals erfasst</th><td><span class="attribute-static-value"><?= h(rackIncidentDate($device['first_seen'])) ?></span></td></tr>
                    <tr><th scope="row">Letzter Check</th><td><span class="attribute-static-value"><?= h(rackIncidentDate($device['last_checked_at'])) ?></span></td></tr>
                <?php endif; ?>
                </tbody>
            </table>
        </div>
        <?php if (!$archived && isAdmin()): ?>
            <div class="device-editor-actions" <?= !$editing ? 'hidden' : '' ?> data-device-actions>
                <a class="button outline" href="<?= h($isNew ? $backTarget : $devicePageUrl) ?>" data-device-edit-cancel>Abbrechen</a>
                <button class="button light" type="submit"><?= $isNew ? 'Gerät anlegen' : 'Änderungen speichern' ?></button>
            </div>
        </form>
        <?php endif; ?>
    </section>

    <?php if (!$isNew): ?>
    <?php
        $lastCommands = json_decode((string) ($device['last_command_log'] ?? '[]'), true);
        if (!is_array($lastCommands) || !array_is_list($lastCommands)) $lastCommands = [];
        $lastCommands = array_values(array_filter($lastCommands, static fn($entry) =>
            is_array($entry)
        ));
        $commandLabels = [
            'success' => 'success',
            'unrecognised' => 'unrecognised command',
            'not_parsable' => 'output not parsable',
            'no_output' => 'nothing found',
            'access_denied' => 'permission denied',
            'failed' => 'execution failed',
            'findings' => 'finding detected',
            'skipped' => 'optional / übersprungen',
        ];
    ?>
    <section class="panel device-commands-panel" id="command-log" aria-labelledby="device-commands-heading"
             data-device-command-log data-device-id="<?= $id ?>">
        <div class="section-top device-commands-heading">
            <div>
                <h2 id="device-commands-heading">Befehlsprotokoll</h2>
                <p>Letzter Prüflauf · <span data-command-log-time><?= h(rackIncidentDate($device['last_command_log_at'] ?? null)) ?></span>
                    · Wird bei jedem Scan überschrieben</p>
            </div>
            <a class="button outline" href="<?= h($devicePageUrl) ?>#command-log">Aktualisieren</a>
        </div>
        <div class="device-command-console" data-command-log-lines aria-label="Letzte Cisco-Befehle und deren Status" aria-live="off">
            <?php if (!$lastCommands): ?>
                <p class="device-command-empty">Noch keine Befehlsdaten vorhanden. Nach der nächsten Geräteprüfung erscheinen hier die Ergebnisse.</p>
            <?php endif; ?>
            <?php foreach ($lastCommands as $entry):
                if (!is_array($entry)) continue;
                $kind = (string) ($entry['status'] ?? 'failed');
                if (!isset($commandLabels[$kind])) $kind = 'failed';
                $isCli = preg_match('/^(?:show|dir|more)\b/i', trim((string) ($entry['command'] ?? ''))) === 1;
            ?>
                <div class="device-command-entry">
                    <div class="device-command-input"><?= $isCli ? '#' : '·' ?> <?= h((string) ($entry['command'] ?? '')) ?></div>
                    <div class="device-command-result state-<?= h(!empty($entry['optional']) && !in_array($kind, ['success', 'findings'], true) ? 'skipped' : $kind) ?>"><span class="device-command-dot" aria-hidden="true"></span><span><?= h($commandLabels[$kind]) ?></span>
                    <?php if (!empty($entry['detail'])): ?><small><?= h((string) $entry['detail']) ?></small><?php endif; ?></div>
                </div>
            <?php endforeach; ?>
        </div>
    </section>
    <script defer src="assets/js/device-command-log.js?v=20261204-1"></script>
    <section class="panel" id="incidents" aria-labelledby="device-incidents-heading">
        <div class="section-top"><h2 id="device-incidents-heading">Incidents <span class="pill <?= $openIssues ? 'red-pill' : 'green-pill' ?>"><?= count($openIssues) ?> offen</span></h2></div>
        <div class="table-scroll">
            <table class="device-issue-table">
                <thead><tr><th>Status</th><th>Typ</th><th>Meldung</th><th>Erstmals</th><th>Zuletzt</th><th>Gelöst</th><th>Aktionen</th></tr></thead>
                <tbody>
                <?php foreach ($allIssues as $issue): ?>
                    <tr>
                        <td><span class="pill <?= $issue['resolved_at'] === null ? 'red-pill' : 'green-pill' ?>"><?= $issue['resolved_at'] === null ? 'Offen' : 'Gelöst' ?></span></td>
                        <td><?= h($issue['type']) ?></td>
                        <td class="issue-description"><?= h($issue['description']) ?></td>
                        <td class="date-cell"><?= h(rackIncidentDate($issue['detected_at'])) ?></td>
                        <td class="date-cell"><?= h(rackIncidentDate($issue['last_seen_at'] ?: $issue['detected_at'])) ?></td>
                        <td class="date-cell"><?= h(rackIncidentDate($issue['resolved_at'])) ?></td>
                        <td class="device-incident-actions">
                            <?php if (!$archived && isAdmin()): ?>
                                <?php if ($issue['resolved_at'] === null): ?><form method="post" action="<?= h($devicePageUrl) ?>#incidents">
                                    <input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="back" value="<?= h($backTarget) ?>"><input type="hidden" name="action" value="resolve_issue"><input type="hidden" name="issue_id" value="<?= (int) $issue['id'] ?>">
                                    <button type="submit" class="small-action secondary-action">Lösen</button>
                                </form><?php endif; ?>
                                <?php if ($issue['source_key'] === null && !str_starts_with((string) $issue['type'], 'Python-Check: ')): ?>
                                    <details class="incident-delete-confirm"><summary>Löschen</summary>
                                        <form method="post" action="<?= h($devicePageUrl) ?>#incidents">
                                            <input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="back" value="<?= h($backTarget) ?>"><input type="hidden" name="action" value="delete_issue"><input type="hidden" name="issue_id" value="<?= (int) $issue['id'] ?>">
                                            <button type="submit" class="small-action secondary-action">Bestätigen</button>
                                        </form>
                                    </details>
                                <?php endif; ?>
                            <?php else: ?>—<?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
                <?php if (!$allIssues): ?><tr><td colspan="7" class="empty-table">Keine Incidents vorhanden.</td></tr><?php endif; ?>
                </tbody>
            </table>
        </div>
        <?php if (!$archived && isAdmin()): ?><details class="detail-add-incident" <?= ($_POST['action'] ?? '') === 'add_issue' && $error ? 'open' : '' ?>><summary>Incident hinzufügen</summary>
            <form class="device-form" method="post" action="<?= h($devicePageUrl) ?>#incidents">
                <input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="back" value="<?= h($backTarget) ?>"><input type="hidden" name="action" value="add_issue">
                <div class="form-row"><label>Typ<select name="type" required>
                    <?php foreach (['Warnung', 'Kritisch', 'Nicht erreichbar', 'Info'] as $type): ?><option value="<?= h($type) ?>" <?= ($_POST['type'] ?? '') === $type ? 'selected' : '' ?>><?= h($type) ?></option><?php endforeach; ?>
                </select></label><label>Meldung<textarea name="description" maxlength="2000" rows="2" required><?= h(($_POST['action'] ?? '') === 'add_issue' ? ($_POST['description'] ?? '') : '') ?></textarea></label></div>
                <div class="dialog-actions"><button class="button light" type="submit">Incident anlegen</button></div>
            </form>
        </details><?php endif; ?>
    </section>
    <?php if (!$archived && isAdmin()): ?><details class="device-remove-panel"><summary>Gerät aus dem Inventar entfernen</summary>
        <form method="post" action="<?= h($devicePageUrl) ?>">
            <input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="back" value="<?= h($backTarget) ?>"><input type="hidden" name="action" value="remove_device">
            <p>Das Gerät wird ausgeblendet; Incidents bleiben erhalten.</p>
            <button type="submit" class="button danger">Gerät entfernen</button>
        </form>
    </details><?php endif; ?>
    <?php endif; ?>
</main>
<?php require __DIR__ . '/../layout/bottom.php'; ?>
