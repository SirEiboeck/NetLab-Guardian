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

Der Installer korrigiert die erforderlichen PHP-/SQLite-Dateirechte vor der Datenbankinitialisierung und erhält bestehende Daten. Der Webserver-DocumentRoot muss auf `/var/www/NetLab_Guardian/public` zeigen. Python-Abhängigkeiten werden in `python_scripts/.venv` lokal installiert. Er installiert **Netmiko 4.8.0** als direkte Python-Abhängigkeit. NAPALM und Genie werden nicht mehr verwendet. Für diese Installation ist Internet-/PyPI-Zugriff oder ein lokaler Python-Paketmirror erforderlich. Die bestehende SQLite-Datei wird beim Start um `device.last_enable_secret_id` erweitert; keine Login-Passwörter werden in der neuen Spalte gespeichert.

## Ergebnisse richtig lesen

- **OK:** Login und Gerätebefehle erfolgreich.
- **OK, no login:** CLI wurde ohne Passwort erreicht. Für den Unterricht ist das kein Fehler.
- **Warnung, kein VTY-Passwort:** Konfigurationsproblem am Cisco-Gerät.
- **Login fehlgeschlagen:** Keine der gespeicherten Kombinationen wurde akzeptiert. Benutzername/Passwort auf dem Gerät prüfen und ggf. weitere konkrete Paare in der Oberfläche speichern.

**Live-Inventar:** Erreichbare neue Geräte werden während des IP-Scans direkt nach dem TCP-Porttest gespeichert und bei der nächsten Statusabfrage (ca. 2,5 Sekunden) im Rack angezeigt. Einträge erhalten zunächst einen vorläufigen Scan-Namen und eine vorläufige HE. Fertigstellen oder Abbrechen des Scans ist dafür nicht nötig. Für die Live-Aktualisierung muss JavaScript im Browser aktiviert sein.

Die Netmiko-Anbindung wurde mit Offline-Mocks geprüft. Ein Test mit installierter
Netmiko-Version und realer Cisco-Hardware ist weiterhin erforderlich.

**Update über eine alte Installation:** Vorher Datenbank und Konfiguration sichern.
Bei Überlagerung alter Dateien `python_scripts/napalm_adapter.py` und
`tests/test_napalm_adapter.py` aus dem alten Projekt entfernen. Eine alte `.venv`
kann ungenutzte NAPALM-Pakete enthalten; für eine saubere Installation die
projektbezogene `.venv` bei gestopptem Scan-Worker neu erstellen lassen.
`storage/` und lokale Konfigurationen nicht löschen. Alte NAPALM-Incidents
gegebenenfalls nach manueller Prüfung schließen.

## Enable-Secrets nach Update

Unter **Zugangsdaten** stehen **Login-Kombinationen** und **Enable-Secrets**
getrennt. Bereits gespeicherte Enable-Secrets werden beim ersten Öffnen der
Datenbank automatisch übernommen. Bei neuen Einträgen müssen Enable-Secrets
nur einmal zentral gespeichert werden, nicht für jeden Benutzer.


Nach dem Aktualisieren der Dateien sollte unter **Zugangsdaten** oben **„Getrennte Verwaltung (Split v2)“** stehen, mit zwei eigenen Schaltflächen zum Hinzufügen. Ist weiterhin ein kombiniertes Login-/Enable-Formular sichtbar, prüfen, ob die ZIP in das aktive DocumentRoot-Projekt entpackt wurde; gegebenenfalls den tatsächlich verwendeten PHP-FPM-Dienst wegen OPcache neu starten und die Browserseite hart neu laden.


## Split-v3-Oberfläche nach dem Update prüfen

Die Seite `app/Views/pages/credentials.php` muss den Text `Getrennte Verwaltung (Split v3)` enthalten. Sie zeigt **Login-Zugänge** (Benutzername, Passwort) und **Enable-Secrets** (nur Secret) in zwei unabhängigen Tabellen mit separaten Formularen.

Der Installer **kopiert keine Projektdateien**. Die ZIP muss daher in genau das Verzeichnis entpackt werden, dessen `public/` als Webserver-DocumentRoot eingerichtet ist. Falls nach dem Update noch die alte Ansicht erscheint, zuerst den DocumentRoot prüfen und anschließend bei Bedarf den PHP-FPM/Apache-OPcache neu laden. Bestehende SQLite-Daten nicht löschen.

### Privileged EXEC und langsamere Cisco-Abfragen

Ab dieser Version müssen die Diagnosebefehle im Cisco-`#`-Modus laufen.
Kann `enable` auch mit hinterlegten Secrets nicht bestätigt werden, wird
kein `show` im `>`-Modus ausgeführt. Passwortloses Enable bleibt zulässig.
`show platform` wird nur über einen engen `| include`-Filter ausgeführt,
mit 60 Sekunden Zeitlimit; andere `show`-Abfragen gemäß `timeout` in `commands.py`.
Nach einem CLI-Timeout wiederholt der Scanner **nicht** den möglicherweise
noch laufenden Befehl, sondern stellt für spätere Prüfungen einmalig eine neue
Telnet-/SSH-Verbindung her und prüft erneut `#`. Nach einem zweiten Timeout
wird die CLI nicht weiter benutzt. Die PHP-Grenze je Gerätecheck beträgt
600 bis 900 Sekunden. Bitte nach Installation einen neuen
Scan starten: Vorherige Befehlslogs stammen ggf. noch aus der alten Version.


### Korrektur bei scheinbar abgelehnten Anmeldungen (27.11.2026)

Bei manchen älteren IOS-Telnet-Dialogen hat der frühere eigene
`write_channel()`-Filter einen erneuten Username-/Password-Write als
fehlgeschlagene Anmeldung behandelt, obwohl Netmiko die Promptfolge noch
bearbeitete. Die Begrenzung wurde entfernt: der Standard-Netmiko-Telnet-Dialog
arbeitet ohne zusätzlichen Filter. Die Verbindungs-/Authentifizierungs-/
Banner-Timeouts sind nun 12/20/20 Sekunden. Die genaue Ursache ist bei
jedem echten Gerät separat zu prüfen; der Scanner behauptet bei einem
fehlgeschlagenen Telnet-Dialog nicht mehr pauschal, das Passwort sei falsch.

Im Befehlsprotokoll steht bei nicht bestätigter Anmeldung die Anzahl der
versuchten Zugangskandidaten (ohne Benutzernamen oder Passwörter). Ein
positiver TCP-Porttest garantiert keine erfolgreiche CLI-Anmeldung. Zum
Gegenprüfen zuerst eine einzelne bekannte Geräte-IP prüfen und einen
wirklich erfolgreichen `Router>`- oder `Router#`-Prompt kontrollieren, bevor
man den gesamten /24-IP-Scan startet.

**Anmeldung unabhängig von PHP testen (nur ein bekanntes Gerät):**

```bash
cd /var/www/NetLab_Guardian
python_scripts/.venv/bin/python python_scripts/diagnose_login.py 10.78.3.6 --username cisco
```

Das Kennwort wird verdeckt abgefragt, der Test stellt nur fest, ob ein Cisco-
EXEC-Prompt (`>` oder `#`) erreichbar ist. Er führt keine Hardware- oder
Konfigurationsbefehle aus. Wenn dieser Test klappt, der normale Rack-Check
aber nicht, liegt das Problem eher in der PHP-Credential-Übergabe oder der
Scan-Abfolge und nicht an einem grundsätzlich falschen Gerätepasswort.


### Prüfung bei Geräten mit sofortigem EXEC-Prompt

Bei Telnet-Geräten, die sofort `Switch#`/`Switch>` zeigen, nutzt der Scanner
jetzt die **bereits funktionierende Sitzung**, anstatt sie nur zur
Credential-Überprüfung mit `exit` zu schließen und neu aufzubauen. Gerade
bei parallel offenem PuTTY und wenigen VTY-Leitungen verhindert dies
unnötige Verbindungsfehler. Eine Anmeldung ohne Login-/Passwortfrage bleibt
`no_login`; gespeicherte Passwörter werden nicht als bestätigt gespeichert.

Falls Verbindungen bei geöffnetem PuTTY hängen, im privilegierten Cisco-EXEC
mit `show users` und `show line` freie/belegte VTY-Leitungen prüfen. Der
Scanner schließt niemals fremde PuTTY-Sitzungen. Ein ausbleibender Prompt
kann jedoch auch andere Ursachen haben und ist kein VTY-Beweis.

Nach der Installation ↻ auf einem Einzelgerät testen und einen Rack-Scan
starten. Modell, Seriennummer und Image werden nur dann ergänzt, wenn das
Cisco-Image die Daten ausdrücklich liefert; nicht unterstützte optionale
Fallback-Befehle zählen nicht als Hardwarefehler.

### Inventar-Update 01.12.2026

Nach der Installation die betroffenen Geräte (etwa den Switch unter
10.78.1.3) erneut prüfen. Ein bestätigter CLI-Hostname überschreibt nun auch
bereits vorhandene Inventar-Hostnamen; wer einen manuellen Alias behalten
möchte, sollte dies beim nächsten Scan berücksichtigen. Für Laufzeit und
System-Image folgen zusätzliche lesende `show version`-Fallbacks. Es gibt
keine neuen DB-Spalten; bestehende Lizenzfelder und Zugangsdaten bleiben
unverändert. Die Zeile zur Credentials-Zuordnung bleibt in den Gerätedaten
auch bei leerer Credential-Tabelle sichtbar.

### Hostname-/Laufzeit-Erkennung 01.12.2026 (Korrektur)

Bei älteren Catalyst-Switches konnte `show version` zwar Modell/Image liefern,
während die Nachfragen für Hostname und Laufzeit erst nach optionalen, teils
langsam reagierenden Befehlen stattfanden. Der Scanner speichert daher den
**beim Login bestätigten EXEC-Prompt** vor allen weiteren CLI-Abfragen und
fragt die Laufzeit – falls sie nicht in `show version` steht – sofort mit
`show version | include uptime` ab. `show version | begin uptime` wird im
Scan nicht mehr automatisch ausgeführt, weil das bei fehlendem Treffer auf
manchen Images unnötig warten kann.

Die Datenbank bekommt keine neuen Spalten. Nach dem Update einen **neuen
Gerätecheck** ausführen; bestehende Inventarwerte werden nicht allein durch
das Entpacken geändert. Falls ein Feld weiterhin fehlt, im PuTTY-Fenster auf
**genau diesem Gerät** diese lesenden Befehle kontrollieren:

```text
show version | include uptime
show running-config | include ^hostname
```

Wenn auch die weiteren Laufzeit-Fallbacks keine passende Zeile liefern,
kann der Scanner keine Laufzeit bestätigen. Optional fehlende Felder lösen
weiterhin keine Hardware-Incidents aus. Kein Passwort oder kompletter
Running-Config-Dump in einen Support-Chat kopieren.

## Upgrade auf IP-/Port-Endpunkte

Vor dem Entpacken laufende Scans abschließen oder abbrechen und `storage/inventory.sqlite` sichern. Die vorhandene Datenbank nicht durch eine leere ersetzen. Nach dem Entpacken `sudo bash install.sh` ausführen. Die Migration ergänzt `device.management_port` mit Standardwert 23. Der Worker wird durch den Installer aktualisiert. Die neue JSON-Liste und Beispiele stehen im README und in `python_scripts/example_json.json`.

## Sicherheitsupdate

Siehe [SECURITY_UPDATE.md](SECURITY_UPDATE.md) für Login-Drosselung, Sessions, die freigegebenen Management-Netze, HTTPS-Konfiguration und Hinweise zum Update. Telnet und Gerätepasswörter bleiben unverändert.
