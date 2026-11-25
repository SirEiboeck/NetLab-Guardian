<?php require __DIR__ . '/../layout/top.php'; ?>
<main class="workspace admin-workspace credentials-workspace">
    <div class="section-top page-title-row">
        <h1>Login-Zugänge &amp; Enable-Secrets</h1>
        <div class="action-cell">
            <a class="button light" href="credentials.php?edit=new#editor">Login-Zugang hinzufügen</a>
            <a class="button outline" href="credentials.php?edit_enable=new#enable-editor">Enable-Secret hinzufügen</a>
        </div>
    </div>
    <p class="credential-reveal-hint">Getrennte Verwaltung (Split v3): Zwei unabhängige Tabellen und zwei separate Formulare. Login-Zugänge sind Benutzername + Passwort; Enable-Secrets werden unabhängig davon gespeichert. Ein Enable-Secret ersetzt keine Telnet-Anmeldung.</p>
    <?php if ($flash): ?><p class="notice success" role="status"><?= h($flash) ?></p><?php endif; ?>
    <?php if ($error): ?><p class="notice error" role="alert"><?= h($error) ?></p><?php endif; ?>
    <?php if ($showEditor): ?>
    <section class="panel editor-panel" id="editor">
        <div class="section-top"><h2><?= $editing ? 'Login bearbeiten' : 'Login-Zugang hinzufügen' ?></h2><a class="text-button" href="credentials.php">Schließen</a></div>
        <form class="device-form" method="post" action="credentials.php<?= $editing ? '?edit=' . (int) $editing['id'] : '?edit=new' ?>#editor" autocomplete="off">
            <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
            <input type="hidden" name="action" value="save">
            <input type="hidden" name="id" value="<?= (int) ($editing['id'] ?? 0) ?>">
            <div class="form-row">
                <label>Benutzername<input name="username" maxlength="128" value="<?= h($formUsername) ?>" autocomplete="off"></label>
                <label>Passwort<input name="password" type="text" maxlength="1024" autocomplete="off" value="<?= h($formPassword) ?>"></label>
            </div>
            <p class="form-hint">Leere Benutzernamen und Passwörter sind für Laborgeräte zulässig. Enable-Secrets werden unabhängig davon verwaltet.</p>
            <div class="dialog-actions"><a class="button outline" href="credentials.php">Abbrechen</a><button class="button light" type="submit">Speichern</button></div>
        </form>
    </section>
    <?php endif; ?>
    <?php if ($deleting): ?>
    <section class="panel" id="delete">
        <h2>Login löschen?</h2><p><strong><?= $deleting['username'] === '' ? '(leer)' : h($deleting['username']) ?></strong></p>
        <form method="post" action="credentials.php?delete=<?= $deleteId ?>#delete">
            <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
            <input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= $deleteId ?>">
            <div class="dialog-actions"><a class="button outline" href="credentials.php">Abbrechen</a><button class="button danger" type="submit">Löschen</button></div>
        </form>
    </section>
    <?php endif; ?>
    <section class="panel">
        <div class="section-top"><h2>1. Login-Zugänge <span class="pill neutral-pill"><?= count($credentials) ?></span></h2><a class="text-button" href="credentials.php?edit=new#editor">Login-Zugang hinzufügen</a></div>
        <p class="credential-reveal-hint">Labor-Zugangsdaten werden für Administratoren direkt angezeigt. Leere Werte stehen als „(leer)“.</p>
        <div class="table-scroll admin-table-wrap"><table class="data-table">
            <thead><tr><th scope="col">Benutzername</th><th scope="col">Passwort</th><th scope="col">Aktionen</th></tr></thead>
            <tbody>
            <?php foreach ($credentials as $credential): ?>
            <tr>
                <td><strong><?= $credential['username'] === '' ? '<em>(leer)</em>' : h($credential['username']) ?></strong></td>
                <td class="credential-display-cell"><span class="credential-password-value"><?= $credential['pwd'] === '' ? '<em>(leer)</em>' : h($credential['pwd']) ?></span></td>
                <td><div class="action-cell"><a class="text-button" href="credentials.php?edit=<?= (int) $credential['id'] ?>#editor">Bearbeiten</a><a class="text-button delete-button" href="credentials.php?delete=<?= (int) $credential['id'] ?>#delete">Löschen</a></div></td>
            </tr>
            <?php endforeach; ?>
            <?php if (!$credentials): ?><tr><td colspan="3">Keine Zugangsdaten vorhanden.</td></tr><?php endif; ?>
            </tbody>
        </table></div>
    </section>

    <?php if ($showEnableEditor): ?>
    <section class="panel editor-panel" id="enable-editor">
        <div class="section-top"><h2><?= $editingEnable ? 'Enable-Secret bearbeiten' : 'Enable-Secret hinzufügen' ?></h2><a class="text-button" href="credentials.php#enable-secrets">Schließen</a></div>
        <form class="device-form" method="post" action="credentials.php<?= $editingEnable ? '?edit_enable=' . (int) $editingEnable['id'] : '?edit_enable=new' ?>#enable-editor" autocomplete="off">
            <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
            <input type="hidden" name="action" value="save_enable">
            <input type="hidden" name="id" value="<?= (int) ($editingEnable['id'] ?? 0) ?>">
            <div class="form-row"><label>Enable-Secret<input name="secret" type="text" maxlength="1024" autocomplete="off" value="<?= h($formEnableSecret) ?>"></label></div>
            <p class="form-hint">Dieses Secret wird bei Bedarf unabhängig von allen Login-Kombinationen geprüft.</p>
            <div class="dialog-actions"><a class="button outline" href="credentials.php#enable-secrets">Abbrechen</a><button class="button light" type="submit">Speichern</button></div>
        </form>
    </section>
    <?php endif; ?>
    <?php if ($deletingEnable): ?>
    <section class="panel" id="enable-delete">
        <h2>Enable-Secret löschen?</h2>
        <form method="post" action="credentials.php?delete_enable=<?= $deleteEnableId ?>#enable-delete">
            <input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
            <input type="hidden" name="action" value="delete_enable"><input type="hidden" name="id" value="<?= $deleteEnableId ?>">
            <div class="dialog-actions"><a class="button outline" href="credentials.php#enable-secrets">Abbrechen</a><button class="button danger" type="submit">Löschen</button></div>
        </form>
    </section>
    <?php endif; ?>
    <section class="panel" id="enable-secrets" data-netlab-credentials-ui="split-v3">
        <div class="section-top">
            <h2>2. Enable-Secrets <span class="pill neutral-pill"><?= count($enableSecrets) ?></span></h2>
            <a class="button light" href="credentials.php?edit_enable=new#enable-editor">Enable-Secret hinzufügen</a>
        </div>
        <p class="credential-reveal-hint">Cisco-Privileged-EXEC (`#`): Enable-Secrets werden global und unabhängig von Benutzernamen und Login-Passwörtern gespeichert. Sie werden nur abgefragt, wenn ein Check höhere Rechte benötigt. Ein Enable-Secret ersetzt niemals den ersten Telnet-Login.</p>
        <div class="table-scroll admin-table-wrap"><table class="data-table">
            <thead><tr><th scope="col">Enable-Secret</th><th scope="col">Aktionen</th></tr></thead>
            <tbody>
            <?php foreach ($enableSecrets as $entry): ?>
            <tr>
                <td class="credential-display-cell"><span class="credential-password-value"><?= $entry['secret'] === '' ? '<em>(leer)</em>' : h($entry['secret']) ?></span></td>
                <td><div class="action-cell"><a class="text-button" href="credentials.php?edit_enable=<?= (int) $entry['id'] ?>#enable-editor">Bearbeiten</a><a class="text-button delete-button" href="credentials.php?delete_enable=<?= (int) $entry['id'] ?>#enable-delete">Löschen</a></div></td>
            </tr>
            <?php endforeach; ?>
            <?php if (!$enableSecrets): ?><tr><td colspan="2">Noch keine Enable-Secrets gespeichert.</td></tr><?php endif; ?>
            </tbody>
        </table></div>
    </section>
</main>
<?php require __DIR__ . '/../layout/bottom.php'; ?>
