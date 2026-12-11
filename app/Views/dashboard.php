<?php require __DIR__ . '/layout/top.php'; ?>
<?php
$total = count($devices);
$healthy = $statusCount('checked');
$warning = $statusCount('warning');
$critical = $statusCount('critical');
$unknown = $statusCount('unknown');
$credentials = $statusCount('credentials');
$unreachable = $statusCount('unreachable');
$canConfig = count(array_filter($devices, static fn($d) => $d['can_config']));
$hardware = count(array_filter($devices, static fn($d) => $d['hardware_problem']));
?>
<main class="workspace dashboard-workspace" id="overview">
    <div class="dashboard-heading">
        <h1>Übersicht</h1>
        <div class="dashboard-heading-actions">
            <a class="button outline" href="export_devices.php">Alle Geräte als CSV</a>
            <a class="button outline" href="details.php">Geräte &amp; Incidents</a>
            <?php if (isAdmin()): ?><a class="button light" href="device.php?back=index.php%23overview">+ Gerät hinzufügen</a><?php endif; ?>
        </div>
    </div>
    <section class="dashboard-panel status-overview" id="status-overview" aria-labelledby="status-overview-heading">
        <div class="panel-heading"><h2 id="status-overview-heading">Statusübersicht</h2></div>
        <p class="readiness-explanation">Konfigurierbar bedeutet: privilegierter CLI-Zugang und Versionsprüfung bestätigt; keine bekannten Zugangs- oder Systemblocker. Der Hauptstatus zählt jedes Gerät einmal. Hardwarebefunde werden zusätzlich unabhängig vom Hauptstatus gezählt. Keine automatische Freigabe bei Hardwaredefekten.</p>
        <div class="readiness-explanation readiness-links">
            <a href="details.php?device_status=can_config#inventory"><strong><?= $canConfig ?> / <?= $total ?></strong> konfigurierbar (CLI)</a>
            <a href="details.php?device_status=hardware#inventory"><strong><?= $hardware ?></strong> mit Hardwareproblem</a>
        </div>
        <div class="donut-grid">
            <?php
            $chartId = 'device-chart';
            $chartTitle = 'Geräte – Hauptstatus';
            $chartTotal = $total;
            $chartCenter = $total;
            $chartCenterLabel = 'Geräte gesamt';
            $chartSegments = [
                ['label' => statusLabel('checked'), 'count' => $healthy, 'tone' => 'healthy', 'filter' => 'checked'],
                ['label' => 'Nur Hardwareproblem', 'count' => $warning, 'tone' => 'warning', 'filter' => 'warning'],
                ['label' => statusLabel('credentials'), 'count' => $credentials, 'tone' => 'credentials', 'filter' => 'credentials'],
                ['label' => statusLabel('unreachable'), 'count' => $unreachable, 'tone' => 'unreachable', 'filter' => 'unreachable'],
                ['label' => statusLabel('critical'), 'count' => $critical, 'tone' => 'critical', 'filter' => 'critical'],
                ['label' => 'Nicht ausreichend geprüft', 'count' => $unknown, 'tone' => 'unknown', 'filter' => 'unknown'],
            ];
            require __DIR__ . '/dashboard/status_chart.php';

            $chartId = 'hardware-chart';
            $chartTitle = 'Hardwarebefunde (alle Geräte)';
            $chartTotal = $total;
            $chartCenter = $hardware;
            $chartCenterLabel = 'Mit Befund';
            $chartSegments = [
                ['label' => 'Hardwareproblem', 'count' => $hardware, 'tone' => 'warning', 'filter' => 'hardware'],
                ['label' => 'Kein offener Hardwarebefund', 'count' => $total - $hardware, 'tone' => 'unknown'],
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
