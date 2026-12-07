(() => {
    'use strict';
    const labels = {
        queued: 'Wartet', running: 'Läuft', completed: 'Abgeschlossen',
        failed: 'Fehler', cancelled: 'Abgebrochen', ok: 'Ohne bekannten Befund', warning: 'Befund / Prüffehler',
        authentication_failed: 'Anmeldung nicht bestätigt',
        error: 'Fehler', timeout: 'Timeout', unreachable: 'Nicht erreichbar',
        skipped: 'Übersprungen'
    };
    const activeStates = new Set(['queued', 'running']);
    const lastRendered = new Map();
    let updatingInventory = false;

    function element(tag, className, content) {
        const item = document.createElement(tag);
        if (className) item.className = className;
        if (content !== undefined) item.textContent = String(content);
        return item;
    }

    function clearRackMarkers(card) {
        card?.querySelectorAll('.device[data-scan-ip], .unpositioned-device[data-scan-ip]').forEach(row => {
            row.classList.remove('scan-in-progress', 'scan-in-queue', 'scan-checked-ok', 'scan-checked-problem');
            row.querySelector('.scan-device-status')?.remove();
            const queueButton = row.querySelector('.device-queue-button');
            if (queueButton && !row.classList.contains('check-excluded')) {
                queueButton.disabled = false;
                queueButton.title = 'Einzelgerät zur Prüf-Queue hinzufügen';
            }
            const link = row.querySelector('.device-row-link');
            if (link?.dataset.scanBaseLabel !== undefined) {
                link.setAttribute('aria-label', link.dataset.scanBaseLabel);
                link.removeAttribute('title');
            }
        });
    }

    function markExistingDevices(card, job) {
        clearRackMarkers(card);
        if (!job) return;
        // Nur vom Backend bereits inventarisierte Geräte markieren; reine
        // IP-Ziele ohne erfolgreichen TCP-Handshake erscheinen nicht im Rack.
        const rackTasks = new Map((job.rack_tasks || []).map(task => [task.ip, task]));
        const shortLabels = {
            queued: 'Wartet', running: 'Prüft', ok: 'OK', warning: 'Problem',
            authentication_failed: 'Login', error: 'Scanfehler', timeout: 'Zeitlimit',
            unreachable: 'Offline', skipped: 'Überspr.', cancelled: 'Stopp'
        };
        card?.querySelectorAll('.device[data-scan-ip], .unpositioned-device[data-scan-ip]').forEach(row => {
            const task = rackTasks.get(row.dataset.scanIp);
            if (!task) return;
            const queueButton = row.querySelector('.device-queue-button');
            if (queueButton && (task.state === 'running' || task.state === 'queued')) {
                queueButton.disabled = true;
                queueButton.title = 'Gerät ist bereits in der Prüf-Queue';
            }
            if (task.state === 'running') row.classList.add('scan-in-progress');
            else if (task.state === 'queued') row.classList.add('scan-in-queue');
            else if (task.state === 'ok') row.classList.add('scan-checked-ok');
            else if (!['skipped', 'cancelled'].includes(task.state)) row.classList.add('scan-checked-problem');
            const status = element('span', `scan-device-status scan-device-status-${task.state}`);
            const description = task.state === 'running' ? (task.stage || 'Gerät wird geprüft')
                : (task.message || labels[task.state] || task.state);
            status.title = description;
            status.setAttribute('aria-label', `Prüfung: ${labels[task.state] || task.state}. ${description}`);
            const link = row.querySelector('.device-row-link');
            if (link) {
                if (link.dataset.scanBaseLabel === undefined) {
                    link.dataset.scanBaseLabel = link.getAttribute('aria-label') || '';
                }
                link.setAttribute('aria-label', `${link.dataset.scanBaseLabel}; Scan: ${labels[task.state] || task.state}`);
                link.title = description;
            }
            if (task.state === 'running') status.append(element('span', 'scan-spinner'));
            status.append(element('span', 'scan-device-status-text', shortLabels[task.state] || task.state));
            const name = row.querySelector('.device-name') || row.querySelector('a:not(.device-row-link)');
            if (name) name.after(status);
            else row.append(status);
        });
    }

    function drawRack(panel, job, online, poolSize) {
        const card = panel.closest('.rack-card');
        if (!job) {
            panel.hidden = true;
            clearRackMarkers(card);
            return;
        }
        panel.hidden = false;
        const cancelButton = panel.querySelector('.scan-cancel-button');
        if (cancelButton) {
            cancelButton.hidden = !activeStates.has(job.state);
            cancelButton.dataset.jobId = String(job.id);
            cancelButton.dataset.rack = panel.dataset.scanRack;
        }
        const state = labels[job.state] || job.state;
        const prefix = job.action === 'scan' ? 'IP-Scan' : 'Gerätecheck';
        panel.querySelector('.scan-queue-title').textContent = `${prefix} #${job.id}`;
        const stateNode = panel.querySelector('.scan-queue-state');
        stateNode.textContent = state;
        stateNode.className = `scan-queue-state scan-state-${job.state}`;
        const percent = job.total ? Math.min(100, Math.round(job.done * 100 / job.total)) : 100;
        const progress = panel.querySelector('.scan-progress-track');
        progress.setAttribute('aria-valuenow', String(percent));
        progress.querySelector('.scan-progress-fill').style.width = `${percent}%`;
        const running = Number(job.breakdown?.running || 0);
        const parts = [`${job.done} / ${job.total} verarbeitet`,
            `${running} gleichzeitig aktiv (Pool: ${poolSize || '?'})`,
            ...(job.manual_pending ? [`${job.manual_pending} Einzelprüfungen wartend/laufend`] : []),
            `${job.successful} erfolgreich`, `${job.failures} mit Problemen`,
            `${job.registered} neu registriert`];
        for (const stateName of ['unreachable', 'authentication_failed', 'timeout', 'skipped', 'cancelled']) {
            const count = Number(job.breakdown?.[stateName] || 0);
            if (count) parts.push(`${count} ${labels[stateName].toLowerCase()}`);
        }
        const outsideRack = Math.max(0, job.total - (job.rack_tasks?.length || 0));
        if (outsideRack) parts.push(`${outsideRack} Ziele nicht im Rack angezeigt`);
        panel.querySelector('.scan-queue-summary').textContent = parts.join(' · ');
        const warning = panel.querySelector('.scan-queue-worker-warning');
        warning.hidden = online || !activeStates.has(job.state);
        warning.textContent = 'Scan-Worker nicht erreichbar. Bitte systemctl status netlab-scan-worker.service prüfen.';
        markExistingDevices(card, job);
    }

    async function updateInventory() {
        if (updatingInventory) return false;
        updatingInventory = true;
        try {
            const response = await fetch(location.pathname + location.search, {
                credentials: 'same-origin', cache: 'no-store', headers: {'X-NetLab-Background': '1'}
            });
            if (response.status === 401) { location.assign('login.php'); return false; }
            if (!response.ok) return false;
            const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
            if (!doc.querySelector('#racks')) return false;
            // Auch die Gerätezahlen im Dashboard unmittelbar aktualisieren.
            for (const selector of ['#status-overview .readiness-links', '#status-overview .donut-grid', '#racks .panel-heading']) {
                const original = document.querySelector(selector);
                const fresh = doc.querySelector(selector);
                if (original && fresh) original.replaceWith(document.importNode(fresh, true));
            }
            for (const rack of [1, 2, 3]) {
                const original = document.getElementById(`rack-${rack}`);
                const fresh = doc.getElementById(`rack-${rack}`);
                if (!original || !fresh) continue;
                const oldStatus = original.querySelector('.rack-heading-title .pill');
                const freshStatus = fresh.querySelector('.rack-heading-title .pill');
                if (oldStatus && freshStatus) oldStatus.replaceWith(document.importNode(freshStatus, true));
                const oldEditor = original.querySelector('textarea[name=settings_json]');
                const freshEditor = fresh.querySelector('textarea[name=settings_json]');
                if (oldEditor && freshEditor && oldEditor.value === oldEditor.defaultValue && document.activeElement !== oldEditor) {
                    oldEditor.defaultValue = freshEditor.defaultValue;
                    oldEditor.value = freshEditor.value;
                }
                const oldFrame = original.querySelector('.rack-frame');
                const freshFrame = fresh.querySelector('.rack-frame');
                if (oldFrame && freshFrame) oldFrame.replaceWith(document.importNode(freshFrame, true));
                // Footer aktualisieren, dabei die bestehende Statusanzeige erhalten.
                const oldFooters = original.querySelectorAll(':scope > .rack-footer');
                const freshFooters = fresh.querySelectorAll(':scope > .rack-footer');
                oldFooters.forEach(item => item.remove());
                freshFooters.forEach(footer => original.append(document.importNode(footer, true)));
            }
            return true;
        } catch (error) {
            console.warn('NetLab: Inventar konnte nicht aktualisiert werden', error);
            return false;
        } finally {
            updatingInventory = false;
        }
    }

    async function poll() {
        if (!document.querySelector('.scan-queue-panel')) return;
        try {
            const response = await fetch(new URL('scan_status.php', location.href), {
                credentials: 'same-origin', cache: 'no-store'
            });
            if (response.status === 401) { location.assign('login.php'); return; }
            if (!response.ok) throw new Error(`HTTP ${response.status}`);
            const data = await response.json();
            const pending = new Map();
            for (const panel of document.querySelectorAll('.scan-queue-panel[data-scan-rack]')) {
                const rack = panel.dataset.scanRack;
                const job = data.racks?.[rack];
                drawRack(panel, job, data.worker_online, data.pool_size);
                if (!job) continue;
                // Schon die erste erfolgreiche TCP-Registrierung triggert ein
                // Neuladen – nicht erst der Abschluss oder Abbruch des Jobs.
                const marker = job.refresh_token || `${job.id}:${job.state}:${job.registered}`;
                if (lastRendered.get(rack) !== marker) {
                    pending.set(rack, marker);
                }
            }
            if (pending.size && await updateInventory()) {
                // Erst nach erfolgreich gerendertem HTML quittieren. Bei
                // Netzwerkfehlern oder parallelem Poll im nächsten Tick erneut.
                for (const [rack, marker] of pending) lastRendered.set(rack, marker);
                for (const panel of document.querySelectorAll('.scan-queue-panel[data-scan-rack]')) {
                    drawRack(panel, data.racks?.[panel.dataset.scanRack], data.worker_online, data.pool_size);
                }
            }
        } catch (error) {
            for (const panel of document.querySelectorAll('.scan-queue-panel')) {
                panel.hidden = false;
                panel.querySelector('.scan-queue-title').textContent = 'Scan-Queue: Status nicht erreichbar';
                const warning = panel.querySelector('.scan-queue-worker-warning');
                warning.hidden = false;
                warning.textContent = 'Statusabfrage fehlgeschlagen. Bitte PHP-Fehlerlog und scan_status.php prüfen.';
            }
            console.warn('NetLab: Scan-Queue-Status derzeit nicht verfügbar', error);
        }
    }

    document.addEventListener('click', async event => {
        const button = event.target.closest?.('.scan-cancel-button');
        if (!button || button.disabled) return;
        const panel = button.closest('.scan-queue-panel');
        const csrf = panel?.closest('.rack-card')?.querySelector('input[name="csrf"]')?.value;
        const feedback = panel?.querySelector('.scan-cancel-feedback');
        if (!csrf) return;
        button.disabled = true;
        if (feedback) feedback.hidden = true;
        try {
            const response = await fetch(new URL('scan_cancel.php', location.href), {
                method: 'POST', credentials: 'same-origin', cache: 'no-store',
                headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                body: new URLSearchParams({csrf, rack: button.dataset.rack,
                    job_id: button.dataset.jobId}).toString()
            });
            let result;
            try { result = await response.json(); }
            catch { throw new Error('Die Antwort konnte nicht gelesen werden. Bitte Seite neu laden.'); }
            if (!response.ok || !result.ok) throw new Error(result.error || 'Abbruch fehlgeschlagen.');
            if (feedback) {
                feedback.textContent = result.message;
                feedback.hidden = false;
            }
            await poll();
        } catch (error) {
            if (feedback) {
                feedback.textContent = error.message || 'Scan konnte nicht abgebrochen werden.';
                feedback.hidden = false;
            }
        } finally {
            button.disabled = false;
        }
    });

    poll();
    window.setInterval(() => { if (!document.hidden) poll(); }, 2500);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) poll(); });
})();
