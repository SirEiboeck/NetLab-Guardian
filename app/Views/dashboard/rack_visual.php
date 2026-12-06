                    <?php
                    $rackDevices = array_values(array_filter($devices,
                        static fn(array $d): bool => $d['rack'] === $rack));
                    $rackReturnUrl = 'index.php' . ($filter === 'issues' ? '?filter=issues' : '') . '#rack-' . $rack;
                    $rackStatuses = array_column($rackDevices, 'status');
                    $rackStatus = 'unknown';
                    foreach (['unreachable', 'credentials', 'critical', 'warning', 'unknown', 'checked'] as $candidate) {
                        if (in_array($candidate, $rackStatuses, true)) { $rackStatus = $candidate; break; }
                    }
                    usort($rackDevices, 'rackCompareDevices');
                    $rackSlots = [];
                    $rackUnpositioned = [];
                    foreach ($rackDevices as $d) {
                        if ($d['unit'] === null) {
                            $rackUnpositioned[] = $d;
                        } else {
                            $rackSlots[] = $d;
                        }
                    }
                    $switches = count(array_filter($rackDevices, static fn($d) => strtolower($d['device_type']) === 'switch'));
                    $routers = count(array_filter($rackDevices, static fn($d) => strtolower($d['device_type']) === 'router'));
                    $editorJson = isAdmin()
                        ? json_encode(rackEditableConfig($rack, $rackDevices, $checkCredentialRows), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)
                        : ''; 
                    ?>
                    <article class="rack-card" id="rack-<?= $rack ?>">
                        <div class="rack-heading">
                            <div class="rack-heading-title">
                                <h3>Rack <?= $rack ?> — <?= h(rackLabel($rack)) ?></h3>
                                <span class="pill <?= pillClass($rackStatus) ?>"><?= h(statusLabel($rackStatus)) ?></span>
                            </div>
                            <?php if (isAdmin()): ?>
                                <div class="rack-actions">
                                    <form method="post" action="index.php#rack-<?= $rack ?>">
                                        <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
                                        <input type="hidden" name="rack" value="<?= $rack ?>">
                                        <input type="hidden" name="mode" value="default">
                                        <button type="submit" name="action" value="check" class="rack-run-button" title="Nur vorhandene, nicht ausgeschlossene Rack-Geräte prüfen">Prüfen</button>
                                        <button type="submit" name="action" value="scan" class="rack-run-button rack-run-scan" title="IP-Bereiche scannen, neue Geräte registrieren und alle zulässigen Ziele prüfen">IP-Scan</button>
                                    </form>
                                </div>
                            <?php endif; ?>
                        </div>
                        <?php if (isAdmin()): ?>
                            <details class="rack-settings">
                                        <summary aria-label="Erweiterte Einstellungen · Rack <?= $rack ?>" title="Erweiterte Einstellungen · Rack <?= $rack ?>">⚙</summary>
                                        <div class="rack-settings-panel">
                                            <form method="post" action="index.php#rack-<?= $rack ?>">
                                                <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
                                                <input type="hidden" name="rack" value="<?= $rack ?>">
                                                <input type="hidden" name="mode" value="custom">
                                                <label for="rack-json-<?= $rack ?>">JSON-Konfiguration für Rack <?= $rack ?></label>
                                                <p>Diese Einstellungen gelten nur für den aktuellen Prüflauf. Zugangsdaten stehen hier im Klartext (nur Admins). Geräte sind eine Liste; dieselbe IP darf mit verschiedenen Ports vorkommen. Ohne port gilt der Standardport.</p>
                                                <textarea id="rack-json-<?= $rack ?>" name="settings_json" rows="13" maxlength="64000" spellcheck="false" autocomplete="off" autocapitalize="off" required><?= h($editorJson) ?></textarea>
                                                <div class="rack-settings-buttons">
                                                    <button type="reset" class="rack-reset-button">Zurücksetzen</button>
                                                    <button type="submit" name="action" value="check" class="rack-run-button rack-run-custom">Nur Geräte prüfen</button>
                                                    <button type="submit" name="action" value="scan" class="rack-run-button rack-run-scan rack-run-custom">IP-Scan + Prüfen</button>
                                                </div>
                                            </form>
                                        </div>
                            </details>
                        <?php endif; ?>
                        <?php if (isAdmin()): ?>
                            <section class="scan-queue-panel" data-scan-rack="<?= $rack ?>"
                                aria-label="Scan-Warteschlange Rack <?= $rack ?>" aria-live="off" hidden>
                                <div class="scan-queue-heading">
                                    <strong class="scan-queue-title">Scan-Warteschlange</strong>
                                    <span class="scan-queue-state">Lädt …</span>
                                    <button type="button" class="scan-cancel-button" hidden>Abbrechen</button>
                                </div>
                                <div class="scan-progress-track" role="progressbar" aria-label="Bearbeitete Geräte"
                                    aria-valuemin="0" aria-valuemax="100" aria-valuenow="0">
                                    <div class="scan-progress-fill"></div>
                                </div>
                                <p class="scan-queue-summary"></p>
                                <p class="scan-queue-worker-warning" hidden></p>
                                <p class="scan-cancel-feedback" role="status" hidden></p>
                                <p class="scan-rack-explanation">Neu erreichbare Geräte erscheinen sofort im Rack, zunächst mit vorläufigem Namen und HE. Über ↻ kannst du auch nur ein Gerät zur Prüfung einreihen. Anmeldung und CLI-Prüfung laufen danach weiter.</p>
                            </section>
                        <?php endif; ?>
                        <?php if (is_array($checkNotice) && (int) $checkNotice['rack'] === $rack): ?>
                            <div class="rack-check-notice notice <?= $checkNotice['success'] ? 'success' : 'error' ?>" role="status">
                                <form class="rack-dismiss-form" method="post" action="index.php#rack-<?= $rack ?>">
                                    <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
                                    <input type="hidden" name="rack" value="<?= $rack ?>">
                                    <input type="hidden" name="mode" value="dismiss_notice">
                                    <button type="submit" class="notice-close" aria-label="Meldung schließen" title="Schließen">×</button>
                                </form>
                                <strong><?= h($checkNotice['message']) ?></strong>
                                <?php if ($checkNotice['failures']): ?>
                                    <ul class="rack-check-errors">
                                        <?php foreach ($checkNotice['failures'] as $failure): ?>
                                            <li><?= h($failure) ?></li>
                                        <?php endforeach; ?>
                                    </ul>
                                <?php endif; ?>
                                <?php if (!empty($checkNotice['registered'])): ?>
                                    <p>Neu im Rack registriert (<?= (int) $checkNotice['registered_count'] ?>):
                                        <?php foreach ($checkNotice['registered'] as $newDevice): ?>
                                            <a href="<?= h(deviceLink((int) $newDevice['id'], $rackReturnUrl)) ?>"><?= h($newDevice['ip']) ?></a>
                                            (<?= h($newDevice['position']) ?>)
                                        <?php endforeach; ?>
                                        <?= $checkNotice['registered_count'] > count($checkNotice['registered']) ? ' …' : '' ?>
                                    </p>
                                <?php endif; ?>
                            </div>
                        <?php endif; ?>
                        <div class="rack-frame" title="Nach IP und Port sortiert; links steht die gespeicherte HE.">
                            <?php $occupiedDisplayUnits = array_column($rackSlots, 'unit');
                            $freeDisplayUnits = array_values(array_diff(range(1, $rackDisplayUnits), $occupiedDisplayUnits));
                            $displayRows = array_merge($rackSlots, array_map(static fn($unit) => ['free_unit' => $unit], $freeDisplayUnits));
                            foreach ($displayRows as $row): ?>
                                <?php if (isset($row['free_unit'])): $unit = $row['free_unit']; ?>
                                    <div class="empty-unit"><span
                                            class="unit"><?= str_pad((string) $unit, 2, '0', STR_PAD_LEFT) ?></span><span>Frei</span>
                                    </div>
                                <?php else:
                                    $d = $row;
                                    $unit = $d['unit'];
                                    $isRouter = strtolower($d['device_type']) === 'router';
                                    $isExcluded = (int) ($d['check_excluded'] ?? 0) === 1; ?>
                                    <div data-scan-ip="<?= h(rackDeviceEndpoint($d)) ?>" class="device <?= h($d['status']) ?> <?= $isRouter ? 'router' : '' ?> <?= trim((string) $d['notes']) !== '' ? 'has-note' : '' ?> <?= $isExcluded ? 'check-excluded' : '' ?>">
                                        <a class="device-row-link" href="<?= h(deviceLink((int) $d['id'], $rackReturnUrl)) ?>"
                                            aria-label="<?= h($d['hostname'] ?: 'Gerät ' . $d['id']) ?>, <?= h(statusLabel($d['status'])) ?>, <?= $d['can_config'] ? 'konfigurierbar' : 'Konfigurierbarkeit nicht bestätigt' ?>, Details öffnen"></a>
                                        <span class="unit"><?= str_pad((string) $unit, 2, '0', STR_PAD_LEFT) ?></span>
                                        <span class="device-name"><span class="device-hostname"><?= h($d['hostname'] ?: 'Gerät ' . $d['id']) ?></span><span class="rack-device-ip"><?= h(rackDeviceEndpoint($d) ?: '—') ?></span></span>
                                        <?php rackLockControl($d, $rack); ?>
                                        <?php if (isAdmin()): ?>
                                            <form class="device-queue-form" method="post" action="index.php#rack-<?= $rack ?>">
                                                <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
                                                <input type="hidden" name="rack" value="<?= $rack ?>">
                                                <input type="hidden" name="mode" value="check_device">
                                                <input type="hidden" name="device_id" value="<?= (int) $d['id'] ?>">
                                                <button class="device-queue-button" type="submit" <?= $isExcluded ? 'disabled' : '' ?>
                                                    title="<?= $isExcluded ? 'Gerät ist von Prüfungen ausgeschlossen' : 'Einzelgerät zur Prüf-Queue hinzufügen' ?>"
                                                    aria-label="<?= h($d['hostname'] ?: $d['management_ip']) ?> zur Prüf-Queue hinzufügen">↻</button>
                                            </form>
                                        <?php endif; ?>
                                        <span class="ports" aria-hidden="true"><?php for ($p = 0; $p < ($isRouter ? 4 : 16); ++$p): ?><i class="port"></i><?php endfor; ?></span>
                                    </div>
                                <?php endif; ?>
                            <?php endforeach; ?>
                        </div>
                        <?php if ($rackUnpositioned): ?>
                            <div class="rack-footer">
                                <div class="unpositioned-devices"><b>Ohne HE zugeordnet:</b>
                                    <?php foreach ($rackUnpositioned as $unpositioned): ?>
                                        <div class="unpositioned-device <?= (int) ($unpositioned['check_excluded'] ?? 0) === 1 ? 'check-excluded' : '' ?>" data-scan-ip="<?= h(rackDeviceEndpoint($unpositioned)) ?>">
                                            <a href="<?= h(deviceLink((int) $unpositioned['id'], $rackReturnUrl)) ?>"><?= h($unpositioned['hostname'] ?: 'Gerät ' . $unpositioned['id']) ?> <span class="rack-device-ip"><?= h(rackDeviceEndpoint($unpositioned) ?: '—') ?></span></a>
                                            <?php rackLockControl($unpositioned, $rack); ?>
                                            <?php if (isAdmin()): ?>
                                                <form class="device-queue-form" method="post" action="index.php#rack-<?= $rack ?>">
                                                    <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
                                                    <input type="hidden" name="rack" value="<?= $rack ?>">
                                                    <input type="hidden" name="mode" value="check_device">
                                                    <input type="hidden" name="device_id" value="<?= (int) $unpositioned['id'] ?>">
                                                    <button class="device-queue-button" type="submit"
                                                        <?= (int) ($unpositioned['check_excluded'] ?? 0) === 1 ? 'disabled' : '' ?>
                                                        title="Gerät zur Prüf-Queue hinzufügen" aria-label="<?= h($unpositioned['hostname'] ?: $unpositioned['management_ip']) ?> zur Prüf-Queue hinzufügen">↻</button>
                                                </form>
                                            <?php endif; ?>
                                        </div>
                                    <?php endforeach; ?>
                                </div>
                                
                            </div>
                        <?php endif; ?>
                        <div class="rack-footer"><span><b><?= count($rackDevices) ?> Geräte</b> · <?= $switches ?> Switches · <?= $routers ?> Router</span><span><?= count($rackSlots) ?> belegt · <?= $rackDisplayUnits ?> HE angezeigt</span></div>
                    </article>
                