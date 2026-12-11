<?php
declare(strict_types=1);

require_once __DIR__ . '/../Support/ProjectPaths.php';

/**
 * Persistente Scan-Aufträge. Der Webrequest schreibt nur in SQLite;
 * der dauerhaft laufende CLI-Worker besitzt keinerlei PHP-Browser-Session.
 * Secrets bleiben in einem geschützten Sidecar außerhalb von public/.
 */
final class ScanQueue
{
    private PDO $pdo;
    private string $secretDir;

    public function __construct(?string $database = null, ?string $secretDir = null)
    {
        $this->pdo = new PDO('sqlite:' . ($database ?? ProjectPaths::database()), null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->pdo->exec('PRAGMA busy_timeout = 5000');
        $this->pdo->exec('PRAGMA foreign_keys = ON');
        $this->secretDir = $secretDir ?? ProjectPaths::storage() . '/scan_jobs';
        $this->migrate();
    }

    private function migrate(): void
    {
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS scan_job (
            id INTEGER PRIMARY KEY,
            rack INTEGER NOT NULL CHECK (rack BETWEEN 1 AND 3),
            action TEXT NOT NULL CHECK (action IN ('check','scan')),
            is_manual INTEGER NOT NULL DEFAULT 0 CHECK (is_manual IN (0,1)),
            state TEXT NOT NULL DEFAULT 'queued' CHECK (state IN ('queued','running','completed','failed')),
            total INTEGER NOT NULL DEFAULT 0,
            done INTEGER NOT NULL DEFAULT 0,
            successful INTEGER NOT NULL DEFAULT 0,
            failures INTEGER NOT NULL DEFAULT 0,
            registered INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL DEFAULT (datetime('now')),
            started_at TEXT,
            finished_at TEXT,
            error_message TEXT
        )");
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS scan_task (
            id INTEGER PRIMARY KEY,
            job_id INTEGER NOT NULL REFERENCES scan_job(id) ON DELETE CASCADE,
            ip TEXT NOT NULL,
            is_discovery INTEGER NOT NULL DEFAULT 0,
            state TEXT NOT NULL DEFAULT 'queued',
            stage TEXT NOT NULL DEFAULT 'Wartet',
            message TEXT NOT NULL DEFAULT '',
            started_at TEXT,
            finished_at TEXT,
            registered INTEGER NOT NULL DEFAULT 0,
            UNIQUE(job_id, ip)
        )");
        // Migration der alten Sperre: Rack-Scans bleiben exklusiv, zusätzliche
        // Einzelgeräte-Aufträge dürfen jedoch parallel dazu eingereiht werden.
        $fields = array_column($this->pdo->query('PRAGMA table_info(scan_job)')->fetchAll(), 'name');
        if (!in_array('is_manual', $fields, true)) {
            $this->pdo->exec('ALTER TABLE scan_job ADD COLUMN is_manual INTEGER NOT NULL DEFAULT 0');
        }
        $this->pdo->exec('DROP INDEX IF EXISTS idx_scan_job_active_rack');
        $this->pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_scan_job_bulk_rack
            ON scan_job(rack) WHERE state IN ('queued','running') AND is_manual=0");
        $this->pdo->exec('CREATE INDEX IF NOT EXISTS idx_scan_task_queue ON scan_task(job_id, state, id)');
        $this->pdo->exec("CREATE TABLE IF NOT EXISTS scan_meta (key TEXT PRIMARY KEY, value TEXT NOT NULL)");
    }

    public function enqueue(int $rack, string $action, array $defaults, array $primary, array $retries, array $scanOnlyIps, bool $manual = false): int
    {
        if ($rack < 1 || $rack > 3 || !in_array($action, ['check', 'scan'], true) || !$primary
            || ($manual && ($action !== 'check' || count($primary) !== 1))) {
            throw new RuntimeException('Für den ausgewählten Auftrag gibt es keine prüfbaren Ziele.');
        }
        if (count($primary) > 2048) {
            throw new RuntimeException('Zu viele Geräte im Scan-Auftrag.');
        }
        if (!is_dir($this->secretDir) || !is_writable($this->secretDir) || is_link($this->secretDir)) {
            throw new RuntimeException('Scan-Queue-Verzeichnis fehlt oder ist nicht beschreibbar. Bitte sudo bash install.sh ausführen.');
        }
        // JSON enthält Zugangsdaten, deshalb niemals in scan_job/scan_task oder öffentlichen Statusantworten speichern.
        $plans = [];
        foreach ($primary as $plan) {
            if (isset($plans[$plan['ip']])) throw new RuntimeException('Doppeltes Prüfziel in der Queue.');
            $plans[$plan['ip']] = $plan;
        }
        $payload = json_encode([
            'defaults' => $defaults, 'plans' => $plans, 'retries' => $retries,
        ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        if (strlen($payload) > 8_000_000) {
            throw new RuntimeException('Zu viele Scan-Daten. Bitte IP-Bereiche oder Credential-Auswahl verkleinern.');
        }
        $secretPath = null;
        try {
            $this->pdo->beginTransaction();
            if ($manual) {
                $ip = (string) $primary[0]['ip'];
                // Gerät nicht mehrfach gleichzeitig prüfen; ein bestehender
                // Rack-Check kann es bereits in seiner Warteschlange haben.
                $active = $this->pdo->prepare("SELECT COUNT(*) FROM scan_task AS t
                    JOIN scan_job AS j ON j.id=t.job_id
                    WHERE t.ip=? AND t.state IN ('queued','running')
                    AND j.state IN ('queued','running')");
                $active->execute([$ip]);
                if ((int) $active->fetchColumn() > 0) {
                    throw new RuntimeException('Dieses Gerät steht bereits in der Prüf-Queue.');
                }
            }
            $stmt = $this->pdo->prepare('INSERT INTO scan_job(rack, action, is_manual, total) VALUES(?, ?, ?, ?)');
            $stmt->execute([$rack, $action, $manual ? 1 : 0, count($plans)]);
            $jobId = (int) $this->pdo->lastInsertId();
            $secretPath = $this->secretPath($jobId);
            $this->writePrivateFile($secretPath, $payload);
            $insert = $this->pdo->prepare('INSERT INTO scan_task(job_id, ip, is_discovery) VALUES (?, ?, ?)');
            foreach ($plans as $ip => $_) {
                $insert->execute([$jobId, $ip, isset($scanOnlyIps[$ip]) ? 1 : 0]);
            }
            $this->pdo->commit();
            return $jobId;
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            if ($secretPath !== null && is_file($secretPath)) @unlink($secretPath);
            if ($error instanceof PDOException && str_contains(strtolower($error->getMessage()), 'unique')) {
                throw new RuntimeException("Rack $rack steht bereits in der Scan-Warteschlange.", 0, $error);
            }
            throw $error;
        }
    }

    private function secretPath(int $jobId): string
    {
        return $this->secretDir . '/job-' . $jobId . '.json';
    }

    private function writePrivateFile(string $file, string $contents): void
    {
        $old = umask(0077);
        try {
            $handle = @fopen($file, 'x'); // keine Symlinks/Überschreibung vorhandener Secrets
        } finally {
            umask($old);
        }
        if (!is_resource($handle)) {
            throw new RuntimeException('Die geschützte Scan-Konfiguration konnte nicht angelegt werden.');
        }
        try {
            $length = strlen($contents);
            for ($offset = 0; $offset < $length;) {
                $n = fwrite($handle, substr($contents, $offset));
                if ($n === false || $n === 0) throw new RuntimeException('Scan-Konfiguration konnte nicht vollständig gespeichert werden.');
                $offset += $n;
            }
            fflush($handle);
        } catch (Throwable $error) {
            fclose($handle);
            @unlink($file);
            throw $error;
        }
        fclose($handle);
    }

    public function readConfig(int $jobId): array
    {
        $file = $this->secretPath($jobId);
        if (is_link($file) || !is_file($file) || !is_readable($file)) {
            throw new RuntimeException('Die geschützte Auftragskonfiguration fehlt. Bitte Auftrag neu starten.');
        }
        $raw = file_get_contents($file);
        $config = json_decode($raw === false ? '' : $raw, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($config) || !isset($config['defaults'], $config['plans'])) {
            throw new RuntimeException('Ungültige Auftragskonfiguration.');
        }
        return $config;
    }

    public function heartbeat(): void
    {
        $this->pdo->prepare("INSERT INTO scan_meta(key,value) VALUES('heartbeat',?)
            ON CONFLICT(key) DO UPDATE SET value=excluded.value")->execute([(string) time()]);
    }

    /** Nur bei exklusivem Scan-Worker-flock aufrufen. */
    public function recoverInterrupted(): void
    {
        $this->pdo->exec("UPDATE scan_task SET state='queued',stage='Wartet (nach Neustart)',started_at=NULL
            WHERE state='running' AND job_id IN (SELECT id FROM scan_job WHERE state IN ('queued','running'))");
    }

    /** Genau einen Task aus dem ältesten offenen Rack-Auftrag übernehmen. */
    public function claim(): ?array
    {
        $this->pdo->beginTransaction();
        try {
            $stmt = $this->pdo->query("SELECT t.id,t.job_id,t.ip,t.is_discovery,j.rack,j.action
                FROM scan_task t JOIN scan_job j ON j.id=t.job_id
                WHERE j.state IN ('queued','running') AND t.state='queued'
                AND NOT EXISTS (SELECT 1 FROM scan_task AS active
                    WHERE active.ip=t.ip AND active.state='running')
                ORDER BY j.is_manual DESC,j.id,t.id LIMIT 1");
            $task = $stmt->fetch();
            if ($task) {
                $this->pdo->prepare("UPDATE scan_job SET state='running',started_at=COALESCE(started_at,datetime('now')) WHERE id=?")
                    ->execute([$task['job_id']]);
                $this->pdo->prepare("UPDATE scan_task SET state='running',stage='Verbindung wird vorbereitet',
                    started_at=datetime('now') WHERE id=?")->execute([$task['id']]);
            }
            $this->pdo->commit();
            return $task ?: null;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    /** Kindprozess liest ausschließlich zuvor atomar übernommene Aufträge. */
    public function claimedTask(int $taskId): ?array
    {
        $stmt = $this->pdo->prepare("SELECT t.id,t.job_id,t.ip,t.is_discovery,j.rack,j.action
            FROM scan_task t JOIN scan_job j ON j.id=t.job_id
            WHERE t.id=? AND t.state='running' AND j.state='running'");
        $stmt->execute([$taskId]);
        $task = $stmt->fetch();
        return $task ?: null;
    }

    public function isTaskRunning(int $taskId): bool
    {
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM scan_task WHERE id=? AND state='running'");
        $stmt->execute([$taskId]);
        return (int) $stmt->fetchColumn() > 0;
    }

    /** Vorläufige Registrierung bereits unmittelbar nach erfolgreichem TCP-Connect anzeigen. */
    public function markRegistered(int $taskId): void
    {
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare("UPDATE scan_task SET registered=1,
                stage='Erreichbar – Inventar aktualisiert, Anmeldung läuft'
                WHERE id=? AND state='running'")->execute([$taskId]);
            $this->pdo->prepare("UPDATE scan_job SET registered=(SELECT COALESCE(SUM(registered),0)
                FROM scan_task WHERE job_id=scan_job.id) WHERE id=(SELECT job_id FROM scan_task WHERE id=?)")
                ->execute([$taskId]);
            $this->pdo->commit();
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $error;
        }
    }

    public function poolSize(int $count): void
    {
        $this->pdo->prepare("INSERT INTO scan_meta(key,value) VALUES('pool_size',?)
            ON CONFLICT(key) DO UPDATE SET value=excluded.value")->execute([(string) $count]);
    }

    public function stage(int $taskId, string $stage): void
    {
        $this->pdo->prepare("UPDATE scan_task SET stage=? WHERE id=? AND state='running'")
            ->execute([substr($stage, 0, 100), $taskId]);
    }

    /** Status und Statistiken in einer Transaktion persistieren, ohne Browser-Session. */
    public function finish(array $task, string $state, string $message, bool $registered = false): void
    {
        $allowed = ['ok', 'warning', 'unreachable', 'authentication_failed', 'error', 'timeout', 'skipped'];
        if (!in_array($state, $allowed, true)) $state = 'error';
        $this->pdo->beginTransaction();
        try {
            $update = $this->pdo->prepare("UPDATE scan_task SET state=?,stage='Abgeschlossen',message=?,
                finished_at=datetime('now'),registered=CASE WHEN registered=1 OR ?=1 THEN 1 ELSE 0 END
                WHERE id=? AND state='running'
                AND job_id IN (SELECT id FROM scan_job WHERE state='running')");
            $update->execute([$state, substr($message, 0, 400), $registered ? 1 : 0, $task['id']]);
            if ($update->rowCount() === 0) {
                // Ein abgestürzter Child-Prozess darf ein bereits gespeichertes
                // Ergebnis nicht nachträglich überschreiben.
                $this->pdo->commit();
                return;
            }
            $stats = $this->pdo->prepare("SELECT COUNT(*) AS done,
                COALESCE(SUM(state='ok'),0) AS successful,
                COALESCE(SUM(state IN ('warning','authentication_failed','error','timeout') OR
                    (state='unreachable' AND is_discovery=0)),0) AS failures,
                (SELECT COALESCE(SUM(t2.registered),0)
                 FROM scan_task AS t2 WHERE t2.job_id=?) AS registered
                FROM scan_task WHERE job_id=? AND state NOT IN ('queued','running')");
            $stats->execute([$task['job_id'], $task['job_id']]);
            $row = $stats->fetch();
            $job = $this->pdo->prepare('SELECT total FROM scan_job WHERE id=?');
            $job->execute([$task['job_id']]);
            $total = (int) $job->fetchColumn();
            $finished = (int) $row['done'] >= $total;
            $this->pdo->prepare("UPDATE scan_job SET done=?,successful=?,failures=?,registered=?,
                state=CASE WHEN ? THEN 'completed' ELSE 'running' END,
                finished_at=CASE WHEN ? THEN datetime('now') ELSE NULL END WHERE id=?")
                ->execute([$row['done'], $row['successful'], $row['failures'], $row['registered'],
                    $finished ? 1 : 0, $finished ? 1 : 0, $task['job_id']]);
            $this->pdo->commit();
            if ($finished) $this->removeConfig((int) $task['job_id']);
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    /** Aktiven Auftrag abbrechen; bereits fertige Geräteergebnisse bleiben erhalten. */
    public function cancel(int $rack, int $jobId): bool
    {
        $this->pdo->beginTransaction();
        try {
            $active = $this->pdo->prepare("SELECT id FROM scan_job
                WHERE id=? AND rack=? AND state IN ('queued','running')");
            $active->execute([$jobId, $rack]);
            if (!$active->fetchColumn()) {
                $this->pdo->commit();
                return false;
            }
            // Zuerst das Job-Gate schließen, damit kein neuer Task beansprucht
            // oder ein laufender Task nachträglich als erfolgreich markiert wird.
            $this->pdo->prepare("UPDATE scan_job SET state='failed',finished_at=datetime('now'),
                error_message='Vom Benutzer abgebrochen.' WHERE id=?")->execute([$jobId]);
            $this->pdo->prepare("UPDATE scan_task SET state='cancelled',stage='Abgebrochen',
                message='Vom Benutzer abgebrochen.',finished_at=datetime('now')
                WHERE job_id=? AND state IN ('queued','running')")->execute([$jobId]);
            $stats = $this->pdo->prepare("SELECT COUNT(*) AS done,
                COALESCE(SUM(state='ok'),0) AS successful,
                COALESCE(SUM(state IN ('warning','authentication_failed','error','timeout') OR
                    (state='unreachable' AND is_discovery=0)),0) AS failures,
                COALESCE(SUM(registered),0) AS registered
                FROM scan_task WHERE job_id=? AND state NOT IN ('queued','running')");
            $stats->execute([$jobId]);
            $row = $stats->fetch();
            $this->pdo->prepare("UPDATE scan_job SET done=?,successful=?,failures=?,registered=? WHERE id=?")
                ->execute([$row['done'], $row['successful'], $row['failures'], $row['registered'], $jobId]);
            $this->pdo->commit();
        } catch (Throwable $error) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $error;
        }
        $this->removeConfig($jobId);
        return true;
    }

    public function failJob(int $jobId, string $message): void
    {
        $this->pdo->prepare("UPDATE scan_job SET state='failed',error_message=?,finished_at=datetime('now') WHERE id=?")
            ->execute([substr($message, 0, 300), $jobId]);
        $this->pdo->prepare("UPDATE scan_task SET state='skipped',stage='Abgebrochen',
            message='Auftrag abgebrochen',finished_at=datetime('now') WHERE job_id=? AND state IN ('queued','running')")
            ->execute([$jobId]);
        $this->removeConfig($jobId);
    }

    private function removeConfig(int $jobId): void
    {
        $file = $this->secretPath($jobId);
        if (is_file($file) && !is_link($file)) @unlink($file);
    }

    /** Nur Statusdaten – niemals Payload, Passwörter, Befehlsausgaben. */
    public function overview(): array
    {
        $heartbeat = $this->pdo->query("SELECT value FROM scan_meta WHERE key='heartbeat'")->fetchColumn();
        $poolSize = $this->pdo->query("SELECT value FROM scan_meta WHERE key='pool_size'")->fetchColumn();
        $runningCount = (int) $this->pdo->query("SELECT COUNT(*) FROM scan_task WHERE state='running'")->fetchColumn();
        $jobs = [];
        for ($rack = 1; $rack <= 3; $rack++) {
            $stmt = $this->pdo->prepare("SELECT * FROM scan_job WHERE rack=? ORDER BY
                CASE WHEN state IN ('queued','running') THEN 0 ELSE 1 END,
                CASE WHEN is_manual=0 THEN 0 ELSE 1 END,id DESC LIMIT 1");
            $stmt->execute([$rack]);
            $job = $stmt->fetch();
            if (!$job) {
                $jobs[(string) $rack] = null;
                continue;
            }
            $taskStmt = $this->pdo->prepare("SELECT ip,state,stage,message,is_discovery,registered FROM scan_task
                WHERE job_id=? AND state='running' ORDER BY id LIMIT 8");
            $taskStmt->execute([$job['id']]);
            $tasks = $taskStmt->fetchAll();
            $taskStmt = $this->pdo->prepare("SELECT ip,state,stage,message,is_discovery,registered FROM scan_task
                WHERE job_id=? AND state='queued' ORDER BY id LIMIT 9");
            $taskStmt->execute([$job['id']]);
            $tasks = array_merge($tasks, $taskStmt->fetchAll());
            // Diagnosefehler nach vorn holen: bei einem /24 wären die letzten
            // zwölf Ergebnisse häufig nur "Port geschlossen" und die eigentlichen
            // Anmelde-/CLI-Fehler würden aus der Anzeige verschwinden.
            $taskStmt = $this->pdo->prepare("SELECT ip,state,stage,message,is_discovery,registered FROM scan_task
                WHERE job_id=? AND state IN ('authentication_failed','warning','error','timeout','cancelled')
                ORDER BY id DESC LIMIT 14");
            $taskStmt->execute([$job['id']]);
            $tasks = array_merge($tasks, $taskStmt->fetchAll());
            $taskStmt = $this->pdo->prepare("SELECT ip,state,stage,message,is_discovery,registered FROM scan_task
                WHERE job_id=? AND state IN ('ok','unreachable','skipped') ORDER BY id DESC LIMIT 6");
            $taskStmt->execute([$job['id']]);
            $tasks = array_merge($tasks, $taskStmt->fetchAll());
            // Auch gerade registrierte IP-Scan-Geräte bekommen sofort ihren
            // laufenden bzw. fertigen Status. Offline-IP-Ziele bleiben unsichtbar.
            $rackTasksStmt = $this->pdo->prepare("SELECT t.ip,t.state,t.stage,t.message
                FROM scan_task AS t
                JOIN scan_job AS j ON j.id=t.job_id
                INNER JOIN device AS d ON t.ip = CASE WHEN d.management_port=23 THEN d.management_ip
                    WHEN instr(d.management_ip, ':') > 0 THEN '[' || d.management_ip || ']:' || d.management_port
                    ELSE d.management_ip || ':' || d.management_port END
                WHERE j.rack=? AND d.removed_at IS NULL AND (d.rack_position = ? OR d.rack_position LIKE ?)
                AND (t.is_discovery=0 OR t.registered=1)
                AND (j.state IN ('queued','running') OR j.id IN (
                    SELECT id FROM scan_job WHERE rack=? ORDER BY id DESC LIMIT 8))
                ORDER BY CASE WHEN t.state IN ('queued','running') THEN 0 ELSE 1 END,
                    t.id DESC LIMIT 1000");
            $rackTasksStmt->execute([$rack, 'Rack ' . $rack, 'Rack ' . $rack . ' /%', $rack]);
            $rackTasks = [];
            foreach ($rackTasksStmt->fetchAll() as $rackTask) {
                $ip = (string) $rackTask['ip'];
                if (!isset($rackTasks[$ip])) $rackTasks[$ip] = $rackTask;
            }
            $rackTasks = array_values($rackTasks);
            // Jede abgeschlossene Einzelgeräteprüfung aktualisiert das Rack,
            // auch wenn parallel weiterhin ein großer IP-Scan läuft.
            $revisionStmt = $this->pdo->prepare("SELECT
                    COUNT(*) AS tasks,
                    COALESCE(SUM(t.state NOT IN ('queued','running')),0) AS finished,
                    COALESCE(SUM(t.registered),0) AS registered,
                    COALESCE(MAX(t.id),0) AS latest
                FROM scan_task AS t JOIN scan_job AS j ON j.id=t.job_id
                WHERE j.rack=? AND (j.state IN ('queued','running') OR j.id IN (
                    SELECT id FROM scan_job WHERE rack=? ORDER BY id DESC LIMIT 8))");
            $revisionStmt->execute([$rack, $rack]);
            $revision = $revisionStmt->fetch();
            $refreshToken = implode(':', array_values($revision));
            $manualCountStmt = $this->pdo->prepare("SELECT COUNT(*) FROM scan_task AS t
                JOIN scan_job AS j ON j.id=t.job_id
                WHERE j.rack=? AND j.is_manual=1 AND t.state IN ('queued','running')");
            $manualCountStmt->execute([$rack]);
            $manualPending = (int) $manualCountStmt->fetchColumn();
            $counter = $this->pdo->prepare('SELECT state,COUNT(*) AS count FROM scan_task WHERE job_id=? GROUP BY state');
            $counter->execute([$job['id']]);
            $breakdown = [];
            foreach ($counter->fetchAll() as $countRow) {
                $breakdown[(string) $countRow['state']] = (int) $countRow['count'];
            }
            $jobs[(string) $rack] = [
                'id' => (int) $job['id'], 'action' => $job['action'],
                'state' => ($job['state'] === 'failed' && $job['error_message'] === 'Vom Benutzer abgebrochen.')
                    ? 'cancelled' : $job['state'],
                'total' => (int) $job['total'], 'done' => (int) $job['done'],
                'successful' => (int) $job['successful'], 'failures' => (int) $job['failures'],
                'registered' => (int) $job['registered'], 'created_at' => $job['created_at'],
                'finished_at' => $job['finished_at'], 'error_message' => $job['error_message'],
                'tasks' => $tasks, 'rack_tasks' => $rackTasks, 'breakdown' => $breakdown,
                'refresh_token' => $refreshToken, 'manual_pending' => $manualPending,
            ];
        }
        return ['worker_online' => is_numeric($heartbeat) && time() - (int) $heartbeat < 15,
            'pool_size' => is_numeric($poolSize) ? (int) $poolSize : 1,
            'running_count' => $runningCount, 'racks' => $jobs];
    }
}
