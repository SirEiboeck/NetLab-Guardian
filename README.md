# NetLab Guardian

Weboberfläche für Gerätebestand, Rack-Scans, Cisco-CLI-Prüfungen, Incidents und Benachrichtigungen. Der Webserver verwendet PHP/SQLite, der Gerätecheck Python/Netmiko und der Scan-Worker systemd.

## Ziel: Vorbereitungscheck für den Schulunterricht

NetLab Guardian prüft **Einsatzbereitschaft**, nicht die Härtung einer Schulnetzwerk-Infrastruktur. Es geht darum, ob Lehrkräfte vor einer Übung ein Gerät reparieren oder dessen Zugang klären müssen. *Kein Passwort*, *kein Enable-Secret* und eine offene VTY-Verbindung sind im Labor für sich genommen **kein Problem**. Ein grüner Status bedeutet **kein Befund in den ausgeführten Checks**, keine Garantie für alle möglichen Hardwarefunktionen oder die Integrität der gesamten Firmware.

Typische relevante Befunde: Gerät nicht erreichbar, gescheiterter Zugang mit den hinterlegten Kombinationen, grundlegend nicht nutzbare CLI, erkannte Hardware-Fehlzustände, Bootprobleme und fehlende Rechte für tatsächlich angeforderte wichtige CLI-Befehle. Historische Logs können Hinweise liefern, beweisen aber keine aktuelle Störung.

### Mehrere Cisco-Plattformen

- Das Standardprofil verwendet `cisco_ios_telnet` und funktioniert mit unterstützten IOS-/IOS-XE-Telnetgeräten. Andere Netmiko-Treiber (z. B. `cisco_nxos` per SSH/Port 22) lassen sich bei Bedarf **pro Gerät in der JSON-Konfiguration** einstellen; sie wurden nicht pauschal für alle Geräte verifiziert.
- `show version` ist die Basisprüfung. Außerdem wird, wenn möglich, `show inventory` sowie ein Hardwarestatus über `show environment` oder `show environment all` gelesen. Die übrigen Befehle stammen weiterhin aus der bestehenden Befehlstabelle/JSON-Einstellung.
- Die Hardwareauswertung meldet eindeutige Fehlerzustände von Lüfter, Netzteil oder Temperatur; nicht bestückte Slots und unverbundene Netzwerkports sind **keine Fehler**.
- Unterschiedliche CLI-Syntax: eindeutig nicht unterstützte Befehle werden als *übersprungen* angezeigt, nicht als Gerätefehler. Scheitert die grundlegende `show version`-Prüfung, bleibt die Einsatzbereitschaft **nicht ausreichend geprüft**. Ältere Incidents zu nicht unterstützten Befehlen werden beim erneuten Durchlauf bereinigt, ohne alte Hardwarebefunde fälschlich aufzulösen.
- Unbekannte Telnet-Credentials bleiben ein Problem **nur dann, wenn damit der Zugriff auf die CLI scheitert**. Leere Credential-Listen sind erlaubt und werden mit einem leeren Anmeldeversuch geprüft. Der Scanner rät keine Passwörter und repariert keine Konfiguration.


## Telnet-Anmeldung

Die unter **Credentials** gespeicherten Paare werden nacheinander ausprobiert. Leere Benutzernamen und Passwörter sind erlaubt. Bei einer zurückgewiesenen Anmeldung wird die Telnet-Verbindung beendet und eine neue für die nächste Kombination aufgebaut. Auch ein unbekannter Login-Banner beendet den kompletten Versuch nicht mehr vorzeitig.

Cisco-Telnet verwendet direkt Netmikos `CiscoIosTelnet.telnet_login()`; es gibt keinen selbstgeschriebenen Anmeldedialog mehr. Netmiko erkennt `Username:`/`Password:` sowie Passwort-only-VTY. Ein direkter CLI-Prompt (VTY `no login`) oder ein Benutzerzugang ohne Passwort kann für Geräteprüfungen genutzt werden. Sobald die Diagnosebefehle erfolgreich sind, gilt das **nicht** als Warnung. Auch ein erfolgreich verwendetes leeres Passwort ist kein Fehler. Ein gesetztes `login` ohne VTY-Passwort oder ein fehlender lokaler Benutzer lässt sich nicht durch den Scanner reparieren.

**Wichtig:** Der Scanner probiert nur gespeicherte Paare, keine automatisch geratenen Passwörter. Ein offener Port 23 beweist keine Anmeldung.

### Inventar-Einträge während des IP-Scans

Unbekannte IPs werden nach erfolgreichem TCP-Handshake auf dem konfigurierten Geräteport unmittelbar in SQLite registriert und erscheinen beim nächsten Status-Poll (ca. 2,5 Sekunden) im Rack, **ohne auf das Scan-Ende zu warten**. Die Zuordnung zu einer HE ist vorläufig; Name, Gerätetyp und Diagnose werden erst nach der CLI-Prüfung aktualisiert. Auch beim Abbruch bleiben bereits registrierte Geräte erhalten. Nicht erreichbare IP-Adressen werden nicht als Geräte angelegt.

## Projektstruktur

- `public/` – Weboberfläche (Webserver-DocumentRoot)
- `app/` – PHP-Controller, Queue, Auswertung und Datenbank
- `python_scripts/` – Netzwerkzugang und Geräteauswertung
- `bin/` – Scan- und Verwaltungsprogramme
- `systemd/` – systemd-Units
- `schema.sql`, `db_internal_api.php`, `install.sh` – Installation/Initialisierung
- `storage/` – lokale Datenbank und Laufzeitdateien (nicht im ZIP enthalten)

Installation und Aktualisierung: [INSTALLATION.md](INSTALLATION.md).

Das Distributions-ZIP enthält einen kleinen Live-Scan-Smoke-Test (`tests/live_scan_smoke.php`) und die Auswertung der Beispiel-Labortests (`LABTESTS.md`). Die vom Anwender separat gelieferten Cisco-Konfigurationsdateien sind nicht enthalten.

### Telnet-Login und Cisco-Enable

Unter **Zugangsdaten** werden Login-Paare (`Benutzername`, `Passwort`) und
**Enable-Secrets** in zwei eigenständigen Tabellen verwaltet. Beim Upgrade
werden bestehende Enable-Secrets einmalig aus der alten Credential-Spalte
übernommen. Zusätzliche Login-Passwörter stehen als Fallback zur Verfügung.
Es müssen keine kombinierten Benutzername/Enable-Passwort-Paare angelegt werden.

Der Scanner führt Lese-Befehle zunächst im vorhandenen User-EXEC-Modus aus.
`enable` wird nur versucht, wenn ein Befehl privilegierte Rechte benötigt.
Wurden alle benötigten Befehle erfolgreich gelesen, ist das Fehlschlagen eines
unnötigen Enable-Versuchs kein eigener Incident. Fehlende Rechte für tatsächlich
benötigte Befehle verhindern die jeweilige Prüfung und werden als Hinweis angezeigt.


### Anmeldungen und Enable-Secrets (Split v2)

Unter **Zugangsdaten** werden Login-Paare und Enable-Secrets in zwei getrennten Tabellen bearbeitet. Bei einem Rack-Check lädt PHP alle gespeicherten Enable-Secrets einmal als globalen Pool; Python prüft sie nur, wenn ein Befehl `#`-Privilegien erfordert. Ein bereits im User-EXEC-Modus erfolgreicher `show`-Befehl löst keinen Enable-Fehler aus.

**Cisco-Hinweis:** `enable secret` ist kein Telnet-Anmeldepasswort. Bei `line vty ...` mit `login local` muss mindestens ein gültiger lokaler `username` existieren. Ohne solchen Benutzer lässt sich die CLI nicht per Telnet erreichen, auch wenn ein Enable-Secret gesetzt ist.

## Bereitschaftsstatus, Einzel-Queue, Scan-Pool

Die drei Unterrichtsstatus, der ↻-Knopf im Rack und die einstellbare globale Scan-Parallelität sind in [QUEUE_UND_BEREITSCHAFT.md](QUEUE_UND_BEREITSCHAFT.md) dokumentiert.
