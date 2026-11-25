<?php
declare(strict_types=1);

requireAdmin();

$currentAdmin = $db->siteUser((string) $_SESSION['user']);
if (!$currentAdmin || $currentAdmin['role'] !== 'admin') {
    http_response_code(403);
    exit('Zugriff nur für aktive Administratoren. Bitte neu anmelden.');
}

$error = '';
$editParam = (string) ($_GET['edit'] ?? '');
$deleteParam = (string) ($_GET['delete'] ?? '');
$editEnableParam = (string) ($_GET['edit_enable'] ?? '');
$deleteEnableParam = (string) ($_GET['delete_enable'] ?? '');
$editId = positiveId($editParam);
$deleteId = positiveId($deleteParam);
$editEnableId = positiveId($editEnableParam);
$deleteEnableId = positiveId($deleteEnableParam);
if (($editParam !== '' && $editParam !== 'new' && !$editId) ||
    ($deleteParam !== '' && !$deleteId) ||
    ($editEnableParam !== '' && $editEnableParam !== 'new' && !$editEnableId) ||
    ($deleteEnableParam !== '' && !$deleteEnableId)) {
    http_response_code(400);
    exit('Ungültige ID.');
}
$editing = $editId ? $db->get('credential', $editId) : null;
$deleting = $deleteId ? $db->get('credential', $deleteId) : null;
$editingEnable = $editEnableId ? $db->get('enable_secret', $editEnableId) : null;
$deletingEnable = $deleteEnableId ? $db->get('enable_secret', $deleteEnableId) : null;
if (($editId && !$editing) || ($deleteId && !$deleting) ||
    ($editEnableId && !$editingEnable) || ($deleteEnableId && !$deletingEnable)) {
    http_response_code(404);
    exit('Eintrag nicht gefunden.');
}

$formUsername = (string) ($editing['username'] ?? '');
$formPassword = (string) ($editing['pwd'] ?? '');
$formEnableSecret = (string) ($editingEnable['secret'] ?? '');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    checkCsrf();
    $action = (string) ($_POST['action'] ?? '');
    try {
        if ($action === 'save') {
            $id = positiveId($_POST['id'] ?? null);
            if ($id && !$db->get('credential', $id)) throw new RuntimeException('Zugang nicht gefunden.');
            if (!is_string($_POST['username'] ?? null) || !is_string($_POST['password'] ?? null)) {
                throw new RuntimeException('Benutzername und Passwort müssen Text sein.');
            }
            $username = trim($_POST['username']);
            $password = $_POST['password'];
            $formUsername = $username;
            $formPassword = $password;
            if (strlen($username) > 128 || preg_match('/[\x00-\x1f\x7f]/', $username)) {
                throw new RuntimeException('Benutzername: maximal 128 Zeichen, keine Steuerzeichen.');
            }
            if (strlen($password) > 1024 || preg_match('/[\x00-\x1f\x7f]/', $password)) {
                throw new RuntimeException('Passwort: maximal 1024 Zeichen, keine Steuerzeichen.');
            }
            foreach ($db->all('credential', [], 10000) as $row) {
                if ((int) $row['id'] !== $id && $row['username'] === $username && $row['pwd'] === $password) {
                    throw new RuntimeException('Dieses Benutzername-Passwort-Paar ist bereits gespeichert.');
                }
            }
            if ($id) {
                $db->update('credential', $id, ['username' => $username, 'pwd' => $password]);
                flash('Zugangsdaten aktualisiert.');
            } else {
                $db->insert('credential', ['username' => $username, 'pwd' => $password]);
                flash('Zugangsdaten gespeichert.');
            }
            redirect('credentials.php');
        } elseif ($action === 'delete') {
            $id = positiveId($_POST['id'] ?? null);
            if (!$id || !$db->get('credential', $id)) throw new RuntimeException('Zugang nicht gefunden.');
            $db->delete('credential', $id);
            flash('Zugangsdaten gelöscht.');
            redirect('credentials.php');
        } elseif ($action === 'save_enable') {
            $id = positiveId($_POST['id'] ?? null);
            if ($id && !$db->get('enable_secret', $id)) throw new RuntimeException('Enable-Secret nicht gefunden.');
            if (!is_string($_POST['secret'] ?? null)) throw new RuntimeException('Enable-Secret muss Text sein.');
            $secret = $_POST['secret'];
            $formEnableSecret = $secret;
            if (strlen($secret) > 1024 || preg_match('/[\x00-\x1f\x7f]/', $secret)) {
                throw new RuntimeException('Enable-Secret: maximal 1024 Zeichen, keine Steuerzeichen.');
            }
            foreach ($db->all('enable_secret', [], 10000) as $row) {
                if ((int) $row['id'] !== $id && $row['secret'] === $secret) {
                    throw new RuntimeException('Dieses Enable-Secret ist bereits gespeichert.');
                }
            }
            if ($id) {
                $db->update('enable_secret', $id, ['secret' => $secret]);
                flash('Enable-Secret aktualisiert.');
            } else {
                $db->insert('enable_secret', ['secret' => $secret]);
                flash('Enable-Secret gespeichert.');
            }
            redirect('credentials.php#enable-secrets');
        } elseif ($action === 'delete_enable') {
            $id = positiveId($_POST['id'] ?? null);
            if (!$id || !$db->get('enable_secret', $id)) throw new RuntimeException('Enable-Secret nicht gefunden.');
            $db->delete('enable_secret', $id);
            flash('Enable-Secret gelöscht.');
            redirect('credentials.php#enable-secrets');
        } else {
            throw new RuntimeException('Unbekannte Aktion.');
        }
    } catch (PDOException $e) {
        $error = 'Datenbankfehler: Änderung wurde nicht gespeichert.';
    } catch (RuntimeException | InvalidArgumentException $e) {
        $error = $e->getMessage();
    }
}

$credentials = $db->all('credential', [], 10000);
usort($credentials, static fn(array $a, array $b): int => strcmp($a['username'], $b['username']) ?: ((int) $a['id'] <=> (int) $b['id']));
$enableSecrets = $db->all('enable_secret', [], 10000);
usort($enableSecrets, static fn(array $a, array $b): int => (int) $a['id'] <=> (int) $b['id']);
$flash = takeFlash();
$showEditor = $editParam === 'new' || $editing !== null;
$showEnableEditor = $editEnableParam === 'new' || $editingEnable !== null;
