/* Statusanzeige für den letzten Prüflauf, nicht zur Befehlseingabe. */
(() => {
    'use strict';
    const panel = document.querySelector('[data-device-command-log]');
    if (!panel) return;
    const lines = panel.querySelector('[data-command-log-lines]');
    const timeLabel = panel.querySelector('[data-command-log-time]');
    const labels = Object.freeze({
        success: 'success',
        unrecognised: 'unrecognised command',
        not_parsable: 'output not parsable',
        no_output: 'nothing found',
        access_denied: 'permission denied',
        failed: 'execution failed',
        findings: 'finding detected',
        skipped: 'optional / übersprungen',
    });
    let lastSnapshot = undefined;
    let busy = false;

    const display = (entries) => {
        lines.replaceChildren();
        if (!entries.some(entry => entry && Object.hasOwn(labels, entry.status))) {
            const empty = document.createElement('p');
            empty.className = 'device-command-empty';
            empty.textContent = 'Noch keine Befehlsdaten vorhanden. Nach der nächsten Geräteprüfung erscheinen hier die Ergebnisse.';
            lines.append(empty);
            return;
        }
        for (const entry of entries) {
            if (typeof entry?.command !== 'string' || !Object.hasOwn(labels, entry.status)) continue;
            const wrapper = document.createElement('div');
            wrapper.className = 'device-command-entry';
            const command = document.createElement('div');
            command.className = 'device-command-input';
            const isCli = /^(?:show|dir|more)\b/i.test(entry.command.trim());
            command.textContent = `${isCli ? '#' : '·'} ${entry.command}`;
            const result = document.createElement('div');
            result.className = `device-command-result state-${entry.optional && !['success', 'findings'].includes(entry.status) ? 'skipped' : entry.status}`;
            const dot = document.createElement('span');
            dot.className = 'device-command-dot';
            dot.setAttribute('aria-hidden', 'true');
            const label = document.createElement('span');
            label.textContent = labels[entry.status];
            result.append(dot, label);
            if (entry.detail) {
                const detail = document.createElement('small');
                detail.textContent = String(entry.detail);
                result.append(detail);
            }
            wrapper.append(command, result);
            lines.append(wrapper);
        }
    };
    const update = async () => {
        if (busy || document.hidden) return;
        busy = true;
        try {
            const id = panel.dataset.deviceId;
            const response = await fetch(`device_command_log.php?id=${encodeURIComponent(id)}`, {
                credentials: 'same-origin', cache: 'no-store'
            });
            if (response.status === 401) { location.assign('login.php'); return; }
            if (!response.ok) return;
            const data = await response.json();
            if (!Array.isArray(data.entries)) return;
            const snapshot = JSON.stringify([data.updated_at, data.entries]);
            if (snapshot === lastSnapshot) return;
            lastSnapshot = snapshot;
            display(data.entries);
            if (data.updated_at) {
                const date = new Date(`${data.updated_at.replace(' ', 'T')}Z`);
                timeLabel.textContent = Number.isNaN(date.getTime()) ? '—' : new Intl.DateTimeFormat('de-AT', {
                    day: '2-digit', month: '2-digit', year: 'numeric',
                    hour: '2-digit', minute: '2-digit', timeZone: 'Europe/Vienna',
                }).format(date);
            } else {
                timeLabel.textContent = '—';
            }
        } catch (_) {
            // Auch ohne Live-Update ist das gespeicherte Protokoll lesbar.
        } finally {
            busy = false;
        }
    };
    window.setInterval(update, 8000);
})();
