<?php
declare(strict_types=1);

require_once __DIR__ . '/ProjectPaths.php';

/**
 * Gemeinsamer advisory Lock für Web-Checks und den systemd-Gerätecheck.
 * Eine vorhandene Datei bedeutet NICHT, dass ein Check läuft: flock() prüft
 * die aktive Sperre des geöffneten Dateideskriptors.
 * Die Datei darf niemals im laufenden Betrieb gelöscht/neu angelegt werden.
 */
final class RackCheckLock
{
    /** @return resource Geöffnete und exklusiv gesperrte Datei; im finally freigeben. */
    public static function acquire(bool $wait = false)
    {
        // Beim erstmaligen Erstellen müssen beide Benutzer schreiben können.
        // Die systemd-UMask=0077 gilt weiterhin für vertrauliche Mail-Dateien,
        // wird aber für dieses eine fopen() kurz auf die gemeinsame Gruppe gesetzt.
        $previousUmask = umask(0007);
        try {
            $lock = @fopen(ProjectPaths::rackLock(), 'c');
        } finally {
            umask($previousUmask);
        }
        if ($lock === false) {
            error_log('[NetLab Guardian] rack_check.lock konnte nicht geöffnet werden: ' . ProjectPaths::rackLock());
            throw new RuntimeException(
                'Die Rack-Sperrdatei kann nicht geöffnet werden. Bitte Besitzer und Rechte von '
                . 'storage/rack_check.lock prüfen (erforderlich: Deploy-Benutzer und Webserver, 0660). '
                . 'Auf dem Server sudo bash install.sh erneut ausführen.'
            );
        }
        $wouldBlock = 0;
        if (!flock($lock, $wait ? LOCK_EX : (LOCK_EX | LOCK_NB), $wouldBlock)) {
            fclose($lock);
            if ($wouldBlock !== 0) {
                throw new RuntimeException('Es läuft tatsächlich bereits ein Gerätecheck oder IP-Scan. Bitte danach erneut starten.');
            }
            throw new RuntimeException('Die Rack-Sperre konnte nicht gesetzt werden. Bitte Dateisystem und PHP-Fehlerlog prüfen.');
        }
        return $lock;
    }
}
