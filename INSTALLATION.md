# NetLab Guardian installieren / aktualisieren

Voraussetzungen: Debian/Ubuntu mit `sudo`, PHP, SQLite, Python und systemd. Der Installer prüft bzw. richtet fehlende Abhängigkeiten ein.

1. **Bei einer bestehenden Installation** die Datei `storage/inventory.sqlite` und die Konfiguration in `config/` sichern. Die ZIP enthält keine bestehenden Datenbank- oder Secret-Dateien.
2. ZIP **direkt** nach `/var/www/NetLab_Guardian` entpacken. Es gibt keinen übergeordneten Projektordner innerhalb der ZIP.
3. Als normaler Benutzer mit `sudo` den Installer ausführen:

   ```bash
   cd /var/www/NetLab_Guardian
   sudo bash install.sh
   ```

   Wird der Installer aus einer Root-Shell gestartet, den Deploy-Benutzer mit `--app-user BENUTZERNAME` angeben. Hilfe: `sudo bash install.sh --help`.

4. Nach dem Update den Worker neu starten und einen neuen Gerätecheck ausführen:

   ```bash
   sudo systemctl restart netlab-scan-worker.service
   ```

Der Installer korrigiert die erforderlichen PHP-/SQLite-Dateirechte vor der Datenbankinitialisierung und erhält bestehende Daten. Der Webserver-DocumentRoot muss auf `/var/www/NetLab_Guardian/public` zeigen. Python-Abhängigkeiten werden in `python_scripts/.venv` lokal installiert.

## Ergebnisse richtig lesen

- **OK:** Login und Gerätebefehle erfolgreich.
- **Warnung, no login:** CLI wurde erreicht, aber es gab keine Passwortprüfung.
- **Warnung, kein VTY-Passwort:** Konfigurationsproblem am Cisco-Gerät.
- **Login fehlgeschlagen:** Keine der gespeicherten Kombinationen wurde akzeptiert. Benutzername/Passwort auf dem Gerät prüfen und ggf. weitere konkrete Paare in der Oberfläche speichern.

**Live-Inventar:** Erreichbare neue Geräte werden während des IP-Scans direkt nach dem TCP-Porttest gespeichert und bei der nächsten Statusabfrage (ca. 2,5 Sekunden) im Rack angezeigt. Einträge erhalten zunächst einen vorläufigen Scan-Namen und eine vorläufige HE. Fertigstellen oder Abbrechen des Scans ist dafür nicht nötig. Für die Live-Aktualisierung muss JavaScript im Browser aktiviert sein.

Die neue Netmiko-Anbindung wurde statisch und mit externen, simulierten Abläufen geprüft. Die Netmiko-Abhängigkeit wird erst bei der Installation über `python_scripts/requirements.txt` bereitgestellt. Ein Live-Test an den Cisco-Geräten ist nötig, um die tatsächlichen Dialoge zu bestätigen.

## Enable-Secrets nach Update

Unter **Zugangsdaten** stehen **Login-Kombinationen** und **Enable-Secrets**
getrennt. Bereits gespeicherte Enable-Secrets werden beim ersten Öffnen der
Datenbank automatisch übernommen. Bei neuen Einträgen müssen Enable-Secrets
nur einmal zentral gespeichert werden, nicht für jeden Benutzer.


Nach dem Aktualisieren der Dateien sollte unter **Zugangsdaten** oben **„Getrennte Verwaltung (Split v2)“** stehen, mit zwei eigenen Schaltflächen zum Hinzufügen. Ist weiterhin ein kombiniertes Login-/Enable-Formular sichtbar, prüfen, ob die ZIP in das aktive DocumentRoot-Projekt entpackt wurde; gegebenenfalls den tatsächlich verwendeten PHP-FPM-Dienst wegen OPcache neu starten und die Browserseite hart neu laden.


## Split-v3-Oberfläche nach dem Update prüfen

Die Seite `app/Views/pages/credentials.php` muss den Text `Getrennte Verwaltung (Split v3)` enthalten. Sie zeigt **Login-Zugänge** (Benutzername, Passwort) und **Enable-Secrets** (nur Secret) in zwei unabhängigen Tabellen mit separaten Formularen.

Der Installer **kopiert keine Projektdateien**. Die ZIP muss daher in genau das Verzeichnis entpackt werden, dessen `public/` als Webserver-DocumentRoot eingerichtet ist. Falls nach dem Update noch die alte Ansicht erscheint, zuerst den DocumentRoot prüfen und anschließend bei Bedarf den PHP-FPM/Apache-OPcache neu laden. Bestehende SQLite-Daten nicht löschen.
