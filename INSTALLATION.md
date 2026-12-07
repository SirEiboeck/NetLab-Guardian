# Installation und Betrieb

Zurück zur [Projektübersicht](README.md).

## Voraussetzungen

- Debian-/Ubuntu-basiertes Linux (z. B. Raspberry Pi OS), systemd und `sudo`
- PHP mit PDO_SQLite, SQLite, Python 3 und ein separat konfigurierter Webserver
- Zugriff auf die vorgesehenen Labornetze sowie für die Installation auf Paketquellen/PyPI oder einen lokalen Paketmirror

Der Installer richtet fehlende Abhängigkeiten ein, erstellt `python_scripts/.venv` mit Netmiko 4.8.0, initialisiert bzw. migriert die SQLite-Datenbank, setzt die Dateirechte und installiert die systemd-Dienste. Er richtet keinen Webserver-VHost und keine TLS-Zertifikate automatisch ein.

## Erstinstallation

1. Projektdateien direkt in das gewünschte Projektverzeichnis entpacken, z. B. `/var/www/NetLab_Guardian`. Der ZIP-Inhalt besitzt keinen zusätzlichen Projektordner.
2. Als normaler Benutzer mit sudo-Rechten im Projektverzeichnis ausführen:

   ```bash
   cd /var/www/NetLab_Guardian
   sudo bash install.sh
   ```

3. Administratorpasswort vergeben und bei Bedarf den Mail-Assistenten durchführen.
4. Webserver-DocumentRoot auf `/var/www/NetLab_Guardian/public` einstellen, HTTPS einrichten und die Anwendung öffnen.
5. Zugangsdaten und Geräte hinterlegen; einen Einzelgerätecheck, einen Rack-Check und bei Bedarf den Mailversand prüfen.

Wird die Installation aus einer Root-Shell gestartet, muss `--app-user BENUTZERNAME` angegeben werden. Der Deploy-Benutzer und der Webserverbenutzer dürfen nicht root sein.

```bash
sudo bash install.sh --help
```

## Bestehende Installation aktualisieren

1. Laufende Prüfaufträge abschließen oder abbrechen; Schreibzugriffe für eine konsistente Sicherung stoppen oder die SQLite-Backup-Funktion verwenden.
2. Projekt, `storage/inventory.sqlite`, lokale Mail-Konfiguration und `security.local.php` (falls vorhanden) sichern. Die geschützte SMTP-Passwortdatei separat sichern, sofern für den Betrieb erforderlich.
3. Neue Projektdateien in das bestehende Projektverzeichnis entpacken. Keine produktive Datenbank oder lokale Konfiguration durch leere Vorlagen ersetzen.
4. `sudo bash install.sh` ausführen. Bestehende Geräte, Incidents und Zugangsdaten bleiben erhalten; notwendige Datenbankfelder werden automatisch ergänzt.
5. Bei Bedarf PHP-FPM/Apache neu laden, damit keine alten OPcache-Dateien verwendet werden. Neu anmelden und neue Geräteprüfungen starten.

**Migration sehr alter Versionen:** Nicht mehr verwendete NAPALM-Dateien (`python_scripts/napalm_adapter.py`, `tests/test_napalm_adapter.py`) sowie Dateien des zurückgenommenen GNS3-Patches (`app/Support/gns3_mode.php`, `tests/test_gns3_mode.php`) können aus alten Installationen entfernt werden. Bei Bedarf die projektbezogene virtuelle Umgebung bei gestoppten Prüfdiensten neu erstellen lassen. Alte NAPALM-Incidents nur nach fachlicher Überprüfung schließen. Eine alte Spalte `gns3_serial_number` wird nicht mehr verwendet und muss nicht manuell gelöscht werden. Historische Enable-Secrets werden automatisch übernommen; der Management-Port ist bei Altgeräten standardmäßig 23.

## Dienste und E-Mail

| systemd-Unit | Funktion |
| --- | --- |
| `netlab-scan-worker.service` | Dauerhafter Scan-Worker für Web-Prüfaufträge |
| `netlab-incident-mail.timer` | Zeitplanung des täglichen Berichts |
| `netlab-incident-mail.service` | Gerätecheck und anschließender Bericht |
| `netlab-incident-mail-now.service` | Sofortiger Gerätecheck mit anschließendem Bericht |
| `netlab-incident-mail-test.service` | Bericht aus dem aktuellen DB-Stand ohne Gerätecheck |

Status und Protokoll kontrollieren:

```bash
systemctl status netlab-scan-worker.service
systemctl list-timers netlab-incident-mail.timer
sudo journalctl -u netlab-scan-worker.service -n 50 --no-pager
sudo journalctl -u netlab-incident-mail.service -n 50 --no-pager
```

Der Installer aktiviert und startet den Worker. Falls nötig, lässt er sich mit `sudo systemctl restart netlab-scan-worker.service` neu starten. Laufende Scans vorher beenden. Die Geräteparallelität ist über die Umgebungsvariable `NETLAB_SCAN_CONCURRENCY` der Worker-Unit konfigurierbar (Standard 6, zulässig 1–20; höhere Werte erst nach Messung).

### E-Mail einrichten

```bash
sudo bash install.sh --setup-mail
sudo bash install.sh --test-mail
```

Die lokale Datei `config/incident_mail.php` enthält unter anderem Zeitzone, Versandzeit, SMTP-Host, Port, TLS-Modus, Absender und Empfänger. Die Vorlage ist `config/incident_mail.example.php` (Standardzeit 07:00, Europe/Vienna). SMTP-Authentifizierung muss beim jeweiligen Mailanbieter zulässig sein.

Das SMTP-Passwort gehört **nicht** in die PHP-Konfiguration. Der Installer fragt es verdeckt ab und speichert es mit systemd-creds verschlüsselt, soweit verfügbar, andernfalls root-geschützt. Für eine Passwortänderung oder die Übernahme manueller Konfigurationsänderungen:

```bash
sudo bash install.sh --set-mail-password
sudo bash install.sh --mail-only
```

Der tägliche Dienst prüft die bekannten, freigegebenen Geräte und versendet anschließend den aktualisierten Incident-Bericht. `--test-mail` versendet nur den Bericht aus dem vorhandenen Datenbankstand. Für eine sofortige vollständige Prüfung mit Versand kann die entsprechende Unit bewusst gestartet werden:

```bash
sudo systemctl start netlab-incident-mail-now.service
```

## Benutzerverwaltung

Administratoren verwalten Geräte, Zugangsdaten und Prüfeinstellungen; Viewer besitzen eingeschränkte Rechte. Ein Benutzer kann lokal als Deploy-Benutzer interaktiv angelegt bzw. aktualisiert werden:

```bash
php bin/user.php lehrkraft viewer
php bin/user.php admin admin
```

Web-Passwörter werden als Hash gespeichert. Neue Passwörter müssen 8–72 Byte lang sein und dürfen keine Nullbytes enthalten. Individuelle, starke Passwörter verwenden. Das Passwort wird nicht als Kommandozeilenargument übergeben. Der Installer kann das Admin-Passwort außerdem mit `--reset-admin` neu abfragen.

## Sicherheit

### Webserver und Raspberry Pi

- DocumentRoot ausschließlich auf `public/` setzen; Verzeichnislisting deaktivieren. Keine Webserver-Aliase auf `storage/`, `app/`, `bin/`, `config/`, `python_scripts/` oder Sicherungsverzeichnisse freigeben. Die vorhandene `storage/.htaccess` ersetzt keinen korrekten DocumentRoot.
- HTTPS mit gültigem bzw. lokal vertrauenswürdigem Zertifikat einrichten und HTTP auf den fest konfigurierten HTTPS-Host umleiten.
- System und Abhängigkeiten aktuell halten, Zugriff auf das interne Netz beschränken, SSH und Firewall absichern sowie regelmäßige Backups einrichten.
- Die Dienste unter den vorgesehenen unprivilegierten Benutzern ausführen. Die vom Installer eingerichteten Rechte und systemd-Schutzparameter nicht unnötig lockern.

### Lokale Sicherheitskonfiguration

Bei Bedarf `security.local.example.php` im Projektstamm nach `security.local.php` kopieren. Eine bereits vorhandene lokale Datei nicht überschreiben. Standardmäßig sind nur folgende Management-Netze erlaubt:

```php
<?php
return [
    'require_https' => true,
    'allowed_networks' => ['10.78.1.0/24', '10.78.2.0/24', '10.78.3.0/24'],
];
```

`require_https` ist standardmäßig **false** und soll erst auf `true` gesetzt werden, wenn HTTPS am Webserver funktioniert. HTTP-Anfragen an PHP werden dann abgelehnt. Bei TLS-Terminierung an einem vertrauenswürdigen Reverse-Proxy muss der Backend-Webserver `HTTPS` serverseitig setzen und direkten Backend-Zugriff unterbinden; beliebige Forwarded-Header werden nicht als TLS-Nachweis akzeptiert. Bei HTTPS wird HSTS gesendet.

Nur tatsächlich benötigte Labornetze in `allowed_networks` aufnehmen und die Installationsrechte für die lokale Konfiguration übernehmen lassen. Die Anwendung prüft Ziele bei Inventareingabe, Planung, TCP-Probe und PHP-Aufruf des Python-Prozesses. Geräte außerhalb erlaubter Netze werden beim täglichen Mail-Check übersprungen; interaktive Prüfungen können eine entsprechende Fehlermeldung liefern. Bestehende Inventareinträge werden nicht automatisch gelöscht. Die Anwendungsprüfung ersetzt keine ausgehende Firewall und gilt nicht für separat gestartete Python-Diagnoseskripte.

### Schutzmaßnahmen der Anwendung

| Maßnahme | Verhalten |
| --- | --- |
| Login-Drosselung | Fünf Versuche pro IP/Benutzer in fünf Minuten, zusätzlich 40 pro IP in fünf Minuten; danach HTTP 429. SQLite-persistent. |
| Sessions | 30 Minuten ohne Benutzeranfrage, höchstens 12 Stunden; automatische Statusabfragen verlängern die Sitzung nicht. |
| Rechteprüfung | Gelöschte Benutzer, Rollenwechsel und geänderte Passwort-Hashes machen bestehende Sessions ungültig. |
| Scan-Grenzen | Höchstens 2048 Ziele und 50.000 Ziel-/Login-Kombinationen pro Plan zusätzlich zur Queue-Begrenzung. |
| Web-Schutz | PDO-Parametrisierung, HTML-Maskierung, CSP, CSRF-Tokens, sichere Cookies bei TLS und allgemeine Fehlermeldungen. |
| systemd | Unprivilegierte Dienstbenutzer, eingeschränkte Schreibpfade, NoNewPrivileges, Kernel- und Geräteschutz. |

Die Login-Drosselung verwendet `REMOTE_ADDR` statt ungeprüfter Forwarded-Header; gemeinsam genutzte Proxy-Adressen können sich das IP-Limit teilen. Sie ersetzt keinen umfassenden Schutz gegen verteilte Angriffe. Bereits laufende Scan-Aufträge werden durch ein Session-Timeout nicht abgebrochen.

**Laborgeräte:** Telnet (Port 23 als Standard) und die Klartextspeicherung der generischen Gerätepasswörter einschließlich Enable-Secrets bleiben bewusst erhalten. Das Admin-JSON bzw. der Zugangsdaten-Editor enthält diese Daten. Diese Betriebsweise nur in isolierten Labornetzen einsetzen, nicht für produktive Infrastruktur. Ausgehende Firewall-Regeln auf die benötigten Management-Netze und Ports beschränken; erforderliches DNS, SMTP und weitere Serverkommunikation berücksichtigen.

## Tests

Alle Befehle im Projektstamm ausführen. Für die PHP-Datenbanktests muss PDO_SQLite im CLI-PHP vorhanden sein. Die Tests sind für Offline-Prüfungen vorgesehen; reale Cisco-Geräte, TLS, systemd und Mailversand müssen zusätzlich vor Ort geprüft werden.

### PHP-Syntax und Funktionstests

```bash
find . -type f -name '*.php' -exec php -l {} \;
```

```bash
for test in tests/test_*.php; do
    echo "=== $test ==="
    php "$test" || exit 1
done
```

| Testdatei | Prüfbereich |
| --- | --- |
| `test_security.php` | Login-Drosselung, Sessions, HTML, HTTPS und Zielnetze |
| `test_device_assessment.php` | Gerätezustand und CLI-Nutzbarkeit |
| `test_device_endpoints.php` | IP-/Port-Endpunkte und Geräteidentität |
| `test_hostname_metadata.php` | Hostname und Metadaten |
| `test_issue_cleanup.php` | Bereinigung von Incidents |
| `test_rack_options.php` | Scan- und Rack-Konfiguration |
| `test_scan_persistence.php` | Speicherung der Prüfresultate |

### Python-Tests

```bash
python_scripts/.venv/bin/python -m unittest discover -s tests -p 'test_*.py' -v
```

Die sechs Python-Testdateien prüfen Befehlsausführung, Geräteanmeldung, Diagnosen, Endpunkte, Lizenzparser und plattformabhängige Metadaten. `OK` bedeutet bestanden, `FAIL`/`ERROR` einen Fehler und `SKIP` einen übersprungenen Test. Übersprungene Tests gelten nicht als bestanden.

Zusätzlich kann der Installer seine Voraussetzungen prüfen:

```bash
sudo bash install.sh --check
```

Vor der Betriebsfreigabe Anmeldung, Rollenwechsel, Passwortänderung, Viewer-Rechte, Rack-/Einzelcheck, Statusabfragen, Mail-Test und HTTPS prüfen. Die automatisierten Tests und statische Codeanalyse stellen keinen vollständigen Penetrationstest dar.

## Fehlerbehebung

| Problem | Vorgehen |
| --- | --- |
| Alte Weboberfläche sichtbar | Aktives Projekt/DocumentRoot prüfen, PHP-OPcache neu laden, Browserseite aktualisieren. |
| Datenbankfehler | PDO_SQLite und vom Installer gesetzte Dateirechte prüfen; Datenbank nicht löschen. |
| Scan bleibt stehen | Worker-Status und Journal prüfen. Nach Abschluss/Abbruch ggf. Worker neu starten. |
| Zielnetz abgelehnt | `allowed_networks` und Inventar prüfen; nur zulässige Labornetze freigeben. |
| Kein Mailversand | SMTP-Konfiguration, Passwort, Timer und Journal kontrollieren; Test-Mail ausführen. |
| CLI-Anmeldung nicht bestätigt | Einzelgerät prüfen. Ein TCP-Erfolg garantiert keinen Login; VTY-Belegung, Login-Dialog und Enable separat kontrollieren. |
| Modell, Laufzeit oder Seriennummer fehlen | Neuen Einzelcheck ausführen und die betreffenden lesenden Cisco-CLI-Ausgaben kontrollieren. Fehlende optionale Werte bedeuten keinen Defekt. |

Für ein bekanntes Laborgerät kann die Anmeldung unabhängig von PHP geprüft werden (IP und Benutzer anpassen):

```bash
python_scripts/.venv/bin/python python_scripts/diagnose_login.py 10.78.3.6 --username cisco
```

Das Kennwort wird verdeckt abgefragt. Der Test prüft den EXEC-Zugang ohne Hardwarediagnose. Bei belegten VTY-Leitungen können `show users` und `show line` auf dem Gerät helfen; ein schweigender Telnet-Dialog allein beweist keine VTY-Belegung. Keine Kennwörter oder vollständigen Running-Config-Dumps in Support-Logs kopieren.
