<?php require __DIR__ . '/layout/top.php'; ?>
<?php
$total = count($devices);
$healthy = $statusCount('checked');
$warning = $statusCount('warning');
$critical = $statusCount('critical');
$unknown = $statusCount('unknown');
?>
<main class="workspace dashboard-workspace" id="overview">
    <div class="dashboard-heading">
        <h1>Übersicht</h1>
        <div class="dashboard-heading-actions">
            <a class="button outline" href="details.php">Geräte &amp; Incidents</a>
            <?php if (isAdmin()): ?><a class="button light" href="device.php?back=index.php%23overview">+ Gerät hinzufügen</a><?php endif; ?>
        </div>
    </div>
    <section class="dashboard-panel status-overview" aria-labelledby="status-overview-heading">
        <div class="panel-heading"><h2 id="status-overview-heading">Statusübersicht</h2></div>
        <p class="readiness-explanation">Einsatzbereit: letzte CLI-Prüfung ohne offene Befunde. Eingriff erforderlich: offene Probleme (z. B. Login, Hardware oder Erreichbarkeit). Nicht ausreichend geprüft: noch keine Prüfung dokumentiert und kein konkreter Fehler bekannt.</p>
        <div class="donut-grid">
            <?php
            $chartId = 'device-chart';
            $chartTitle = 'Geräte';
            $chartTotal = $total;
            $chartCenter = $total;
            $chartCenterLabel = 'Geräte gesamt';
            $chartSegments = [
                ['label' => 'Einsatzbereit', 'count' => $healthy, 'tone' => 'healthy'],
                ['label' => 'Eingriff erforderlich', 'count' => $warning + $critical, 'tone' => 'critical'],
                ['label' => 'Nicht ausreichend geprüft', 'count' => $unknown, 'tone' => 'unknown'],
            ];
            require __DIR__ . '/dashboard/status_chart.php';

            $chartId = 'incident-chart';
            $chartTitle = 'Incidents';
            $chartTotal = (int) $incidentCounts['all'];
            $chartCenter = (int) $incidentCounts['open'];
            $chartCenterLabel = 'Offen';
            $chartSegments = [
                ['label' => 'Offen', 'count' => (int) $incidentCounts['open'], 'tone' => 'open'],
                ['label' => 'Gelöst', 'count' => (int) $incidentCounts['resolved'], 'tone' => 'resolved'],
            ];
            require __DIR__ . '/dashboard/status_chart.php';
            ?>
        </div>
    </section>
    <?php require __DIR__ . '/dashboard/racks.php'; ?>
</main>
<?php require __DIR__ . '/layout/bottom.php'; ?>
