<section class="dashboard-panel" id="racks" aria-labelledby="racks-heading">
    <div class="panel-heading">
        <h2 id="racks-heading">Racks</h2>
        <nav class="incident-filters" aria-label="Racks filtern">
            <a class="incident-filter <?= $filter === 'all' ? 'active' : '' ?>" href="index.php?filter=all#racks">Alle <span>3</span></a>
            <a class="incident-filter <?= $filter === 'issues' ? 'active' : '' ?>" href="index.php?filter=issues#racks">Mit Problemen <span><?= count($problemRacks) ?></span></a>
        </nav>
    </div>
    <fieldset class="rack-highlight-filters" data-rack-highlight>
        <legend>Geräte nach Befund einfärben</legend>
        <div class="rack-highlight-options">
            <?php foreach (['hardware' => 'Hardwareprobleme', 'unreachable' => 'Nicht erreichbar', 'credentials' => 'Login / Enable', 'critical' => 'Prüfung / Systemproblem', 'unknown' => 'Nicht ausreichend geprüft', 'checked' => 'Ohne bekannte Befunde'] as $value => $label): ?>
                <label><input type="checkbox" value="<?= h($value) ?>"><span class="rack-filter-swatch rack-tone-<?= h($value) ?>" aria-hidden="true"></span><?= h($label) ?></label>
            <?php endforeach; ?>
            <button type="button" class="button outline" data-rack-highlight-reset>Alle Statusfarben</button>
        </div>
        <p class="panel-footnote">Mehrfachauswahl möglich. Nicht passende Geräte bleiben neutral. Ohne Auswahl gelten die normalen Statusfarben.</p>
    </fieldset>
    <?php
    $displayRacks = $filter === 'issues' ? array_keys($problemRacks) : [3, 2, 1];
    rsort($displayRacks);
    ?>
    <?php if ($displayRacks): ?>
        <div class="rack-gallery" aria-label="Rack-Belegung">
            <?php foreach ($displayRacks as $rack): ?>
                <?php require __DIR__ . '/rack_visual.php'; ?>
            <?php endforeach; ?>
        </div>
    <?php else: ?>
        <p class="empty-table rack-empty">Keine Racks mit offenen Problemen.</p>
    <?php endif; ?>
</section>
