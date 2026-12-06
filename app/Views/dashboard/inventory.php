<section class="dashboard-panel" id="inventory" aria-labelledby="inventory-heading">
    <div class="panel-heading">
        <div><h2 id="inventory-heading">Geräte</h2></div>
        <form class="inventory-search" method="get" action="details.php#inventory">
            <label class="visually-hidden" for="device-query">Gerät oder IP suchen</label>
            <input id="device-query" name="q" type="search" value="<?= h($query) ?>" placeholder="Hostname, IP, Modell suchen …">
            <label class="visually-hidden" for="device-status">Gerätestatus</label>
            <select id="device-status" name="device_status">
                <?php foreach (['all' => 'Alle Status', 'can_config' => 'Konfigurierbar (CLI)', 'hardware' => 'Alle Hardwareprobleme', 'checked' => statusLabel('checked'), 'warning' => 'Nur Hardwareproblem (Hauptstatus)', 'credentials' => statusLabel('credentials'), 'unreachable' => statusLabel('unreachable'), 'critical' => statusLabel('critical'), 'unknown' => statusLabel('unknown')] as $value => $label): ?>
                    <option value="<?= h($value) ?>" <?= $deviceStatusFilter === $value ? 'selected' : '' ?>><?= h($label) ?></option>
                <?php endforeach; ?>
            </select>
            <button type="submit" class="button outline">Suchen</button>
            <?php if ($query !== '' || $deviceStatusFilter !== 'all'): ?><a class="text-button" href="details.php#inventory">Zurücksetzen</a><?php endif; ?>
        </form>
    </div>
    <?php
    $inventoryParams = [];
    if ($deviceStatusFilter !== 'all') $inventoryParams['device_status'] = $deviceStatusFilter;
    if ($query !== '') $inventoryParams['q'] = $query;
    if ($incidentFilter !== 'open') $inventoryParams['incidents'] = $incidentFilter;
    $inventoryReturnUrl = 'details.php' . ($inventoryParams ? '?' . http_build_query($inventoryParams) : '') . '#inventory';
    ?>
    <div class="table-scroll data-table-wrap">
        <table class="data-table inventory-table">
            <thead><tr><th scope="col">Hostname</th><th scope="col">Typ / Modell</th><th scope="col">Management-IP</th><th scope="col">Rack / HE</th><th scope="col">Status</th><th scope="col">Letzter Check</th><th scope="col"><span class="visually-hidden">Aktion</span></th></tr></thead>
            <tbody>
                <?php foreach ($visible as $d): ?>
                <tr>
                    <td><a class="table-primary-link" href="<?= h(deviceLink((int) $d['id'], $inventoryReturnUrl)) ?>"><?= h($d['hostname'] ?: 'Gerät ' . $d['id']) ?></a><?= trim((string) $d['notes']) !== '' ? ' <span class="has-note-tag" title="Notiz vorhanden">Notiz</span>' : '' ?></td>
                    <td><strong><?= h($d['device_type'] ?: 'Unbekannt') ?></strong><?php if (trim((string) ($d['model'] ?? '')) !== ''): ?><small class="inventory-model-detail"><?= h($d['model']) ?></small><?php endif; ?></td>
                    <td class="mono-cell"><?= h(rackDeviceEndpoint($d) ?: '—') ?></td>
                    <td><?= h($d['rack_position'] ?: 'Nicht zugeordnet') ?></td>
                    <td><span class="pill <?= pillClass($d['status']) ?>"><?= h(statusLabel($d['status'])) ?></span> <?php if ($d['hardware_problem'] && $d['status'] !== 'warning'): ?><span class="pill amber-pill">Hardwareproblem</span><?php endif; ?> <span class="pill <?= $d['can_config'] ? 'green-pill' : 'neutral-pill' ?>"><?= $d['can_config'] ? 'Konfigurierbar (CLI)' : 'Konfigurierbarkeit nicht bestätigt' ?></span><?php if ((int) ($d['check_excluded'] ?? 0) === 1): ?> <span class="pill neutral-pill">Ausgeschlossen</span><?php endif; ?></td>
                    <td class="date-cell"><?= h(rackIncidentDate($d['last_checked_at'])) ?></td>
                    <td><a class="table-action" href="<?= h(deviceLink((int) $d['id'], $inventoryReturnUrl)) ?>">Ansehen</a></td>
                </tr>
                <?php endforeach; ?>
                <?php if (!$visible): ?><tr><td colspan="7" class="empty-table">Keine Geräte gefunden.</td></tr><?php endif; ?>
            </tbody>
        </table>
    </div>
    <p class="panel-footnote"><?= count($visible) ?> von <?= count($devices) ?> Geräten angezeigt</p>
</section>
