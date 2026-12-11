# NetLab Guardian

NetLab Guardian ist eine Webanwendung zur Überprüfung der Einsatzbereitschaft von Cisco-Netzwerkgeräten im Schullabor. Lehrkräfte können vor Unterrichtsbeginn den Gerätebestand kontrollieren, Zugangs- und Hardwareprobleme erkennen und notwendige Maßnahmen einleiten.

## Funktionen

- Geräteinventar mit Rack-Zuordnung, IP-Adresse und Management-Port
- Einzelgeräteprüfungen, Rack-Checks und automatische Erkennung neuer Geräte per IP-Scan
- CLI-Prüfung mit gespeicherten Login-Kombinationen und separaten Enable-Secrets
- Erkennung von Modell, Geräteklasse, Seriennummer, Hostname, Betriebssystem, Firmware, System-Image, Laufzeit und verfügbaren Lizenzinformationen
- Hardware- und Systemdiagnosen, Incident-Verwaltung und Befehlsprotokoll
- Dashboard mit Gerätestatus und separater Hardwareübersicht
- Zeitgesteuerte Geräteprüfung mit anschließendem E-Mail-Bericht
- Benutzerverwaltung mit Administrator- und Viewer-Rollen

## Architektur

| Komponente | Aufgabe |
| --- | --- |
| PHP | Weboberfläche, Benutzerverwaltung, Scan-Planung und Verarbeitung der Ergebnisse |
| SQLite | Geräteinventar, Zugangsdaten, Incidents und Prüfaufträge |
| Python / Netmiko 4.8.0 | Netzwerkverbindungen, Cisco-CLI-Abfragen und Auswertung |
| systemd | Dauerhafter Scan-Worker und zeitgesteuerter E-Mail-Dienst |

PHP startet die Python-Prüfung und übergibt die Prüfdaten als JSON. Die Ergebnisse werden in SQLite gespeichert und in der Weboberfläche angezeigt. Der Scan-Worker verarbeitet Prüfaufträge unabhängig vom Browser; Rack-Scans bleiben beim Seitenwechsel erhalten. Geräte können parallel geprüft werden (standardmäßig sechs im Worker; Konfiguration über `NETLAB_SCAN_CONCURRENCY`, 1–20).

## Installation und Dokumentation

- [INSTALLATION.md](INSTALLATION.md) – Installation, Updates, E-Mail, Sicherheit, Tests und Fehlerbehebung
- [python_scripts/COMMANDS.md](python_scripts/COMMANDS.md) – Diagnosebefehle und Python-Prüfungen erweitern

Die Installation erfolgt auf einem Debian-/Ubuntu-basierten Linux-System mit systemd, beispielsweise Raspberry Pi OS. Der Installer richtet Abhängigkeiten, Dateirechte, Datenbank und Dienste ein. Der Webserver muss separat auf `public/` als DocumentRoot eingestellt werden.

## Verwendung

### Geräte prüfen

Unter **Zugangsdaten** werden Login-Paare und Enable-Secrets unabhängig voneinander verwaltet. Standardmäßig wird Cisco IOS/IOS XE über Telnet (Port 23) geprüft. Andere Netmiko-Treiber und Ports können pro Gerät im JSON angegeben werden; eine allgemeine Kompatibilität mit allen Cisco-Plattformen ist nicht nachgewiesen.

- **Nur Geräte prüfen:** gespeicherte bzw. explizit eingetragene Endpunkte prüfen.
- **IP-Scan + Prüfen:** zusätzlich die konfigurierten Adressbereiche nach erreichbaren Geräteports durchsuchen.
- **Einzelgeräteprüfung (↻):** ein bestimmtes Gerät erneut prüfen.

Neu entdeckte Endpunkte werden nach erfolgreichem TCP-Porttest sofort inventarisiert und beim nächsten Statusabruf (ca. 2,5 Sekunden) angezeigt. Der Name ist zunächst vorläufig; eine physische Höheneinheit wird nicht ermittelt. Bereits registrierte Geräte bleiben auch bei einem Scan-Abbruch erhalten. Ein offener Port ist noch kein Beleg für einen erfolgreichen CLI-Zugang.

### Scan-Konfiguration und GNS3

Ein Endpunkt besteht aus IP-Adresse **und** Management-Port. Mehrere Geräte mit gleicher IP und unterschiedlichen Ports sind möglich. Beispiel für einen GNS3-Aufbau mit bereitgestelltem CLI-Zugang:

```json
{
  "devices": [
    {"10.78.2.1": {"port": 5001}},
    {"10.78.2.1": {"port": 5002}},
    {"10.78.2.3": {}}
  ]
}
```

`credentials`, `defaults` und `discover` sind in der Weboberfläche optional. `defaults.port` setzt den Standardport für Einträge ohne eigenen Port und den zusätzlichen IP-Scan. `discover.ranges` wird nur bei **IP-Scan + Prüfen** verwendet. Das alte IP-Map-Format bleibt möglich, unterstützt aber keine mehrfach belegten IP-Adressen. `Port` ist ein Alias für `port`. Doppelte Endpunkte werden abgelehnt; Prüfausschlüsse gelten pro Endpunkt. Bereits einem anderen Rack zugeordnete Endpunkte werden nicht verschoben. Temporäre Login-Paare im Admin-JSON werden nicht als neue Zugangsdaten gespeichert.

### Anmeldung und Enable

Netmiko verarbeitet den Telnet-Anmeldedialog. Der Scanner versucht ausschließlich hinterlegte Kombinationen sowie einen leeren Anmeldeversuch; er generiert keine Passwörter. Ein direkter EXEC-Prompt ohne Login ist im Labor zulässig. Die bereits funktionierende Sitzung wird weiterverwendet; fremde Telnet-/PuTTY-Sitzungen werden nicht geschlossen.

Ein erfolgreicher Login und der Wechsel in den Privileged-EXEC-Modus (`#`) sind getrennte Prüfschritte. Diagnosebefehle werden erst nach bestätigtem `#` ausgeführt. Fehlende Enable-Rechte gelten als Zugangsproblem, nicht als Hardwaredefekt. Passwortloser Zugang ist zulässig, wenn die CLI nutzbar ist. Bei VTY-Password-only wird nur das Passwort bestätigt; bei `no_login` wird keine gespeicherte Credential-ID bestätigt.

## Bewertung der Einsatzbereitschaft

Ziel ist die Nutzbarkeit für den Unterricht, **kein Security-Audit der Netzwerkgeräte**.

Die Übersicht unterscheidet sechs exklusive Hauptgruppen: ohne bekannte Befunde, Hardwareproblem, Zugangsdaten unbekannt/Enable fehlt, nicht erreichbar, Prüfung/Systemproblem und nicht ausreichend geprüft. Bei mehreren Befunden haben Zugangs-/Systemblocker Vorrang. Hardwareprobleme werden unabhängig davon zusätzlich gezählt.

| Befund | Bewertung |
| --- | --- |
| Funktionsfähiger Login ohne Passwort oder passwortloses Enable | Kein Problem |
| Keine akzeptierte Anmeldung / `#` nicht erreichbar | Zugang klären; Prüfung unvollständig |
| Geräteport nicht erreichbar | Erreichbarkeit prüfen |
| Keine auswertbare Versions-Basisprüfung | Prüfung unvollständig |
| Eindeutiger Lüfter-, Netzteil- oder Temperaturfehler | Hardwarebefund |
| Optionaler Befehl fehlt oder ist nicht auswertbar | Neutraler Diagnosehinweis, kein automatischer Defekt |
| Unbelegter Port oder Slot | Kein Defekt |
| Historische Reload-/Logging-Meldung | Hinweis, kein automatischer Beweis einer aktuellen Störung |

**Konfigurierbar (CLI)** bedeutet, dass im letzten Scan privilegierter EXEC-Zugang und eine auswertbare Versionsprüfung bestätigt wurden und keine Zugangs-/Systemblocker offen sind. Ein Hardwarebefund schließt die technische CLI-Nutzbarkeit nicht automatisch aus. Die Lehrkraft entscheidet über die tatsächliche Freigabe. Der Scanner bestätigt weder Schreibrechte im Konfigurationsmodus noch die physische Betriebssicherheit.

Ein grüner Status bedeutet lediglich, dass die ausgeführten Checks keinen Befund ergaben. Nicht ausgewertete Hardwarebefunde werden nicht automatisch geschlossen. Prüfzeitpunkt, Protokoll, Anmeldeart, bestätigte Zugangsdaten und automatische Incidents werden gemeinsam gespeichert.

### Inventar und Geräteidentität

Gerätedaten stammen aus `show version`, `show inventory`, gezielten CLI-Fallbacks und dem bestätigten EXEC-Prompt. Fehlende oder unbelegte Angaben bleiben unbekannt. Die Geräteklasse wird anhand der Hardware bzw. Modellfamilie bestimmt, nicht anhand des Hostnamens (z. B. IOSv als Router, IOSvL2 als Switch). Ein bestätigter CLI-Hostname überschreibt einen manuell vergebenen Inventarnamen. Das aktive System-Image wird nicht aus einer BOOT-Variable abgeleitet. Feste IOS-Feature-Sets werden getrennt von Lizenzdaten erfasst.

Die Seriennummer ist die Geräteidentität, sofern sie gültig und eindeutig ist. Wird am gleichen Endpunkt eine andere gültige Seriennummer erkannt, wird das bisherige Gerät archiviert und das neue mit bisheriger Adresse, Port und Rack angelegt. Alte Befunde, Notizen und Zugangsdaten-Zuordnungen werden nicht übernommen. Ein bekanntes archiviertes Gerät kann beim Wiedereinbau reaktiviert werden. Doppelte aktive Seriennummern erzeugen einen Identitätskonflikt; leere Angaben und Platzhalter lösen keinen Austausch aus.

Für GNS3 existiert kein separater Testmodus. Bei identischen virtuellen Seriennummern isolierte Testdatenbanken verwenden oder eindeutige Testwerte in Offline-Fixtures simulieren.

### Befehlsprotokoll

Die Gerätedetailansicht zeigt die Ergebnisse des letzten Scans einschließlich Ausführungs- und Auswertungsstatus. Das Protokoll enthält keine Passwörter oder vollständigen CLI-Rohdaten. Bestätigte Zugangsdaten sind nur für berechtigte Administratoren sichtbar; frühere bestätigte Zuordnungen können als zuletzt erfolgreich verwendete Daten erhalten bleiben. Ein nicht benötigtes oder nicht bestätigtes Enable-Secret wird mit `—` dargestellt.

## Sicherheit

Die Webanwendung verwendet PDO Prepared Statements, HTML-Ausgabemaskierung, CSP, CSRF-Tokens, Rollenprüfungen, Passwort-Hashes, Login-Drosselung und zeitlich begrenzte Sessions. Scan-Ziele werden auf freigegebene Labornetze eingeschränkt. Die systemd-Dienste laufen mit eingeschränkten Berechtigungen.

Telnet und im Klartext gespeicherte Gerätezugangsdaten sind bewusst Teil des isolierten Laborbetriebs. Sie sind nicht für produktive Infrastruktur vorgesehen. Für die Weboberfläche HTTPS aktivieren und die Netzwerkgrenzen zusätzlich mit Firewall-Regeln durchsetzen. Details: [INSTALLATION.md – Sicherheit](INSTALLATION.md#sicherheit).

## Projektstruktur

```text
public/          Weboberfläche und statische Dateien
app/             PHP-Controller, Services, Checks und Datenbankzugriff
python_scripts/  Netzwerkzugriff, Diagnosebefehle und Auswertung
bin/             Scan-Worker, Mail-Dienst und Benutzerverwaltung
systemd/         Dienst- und Timer-Vorlagen
config/          Lokale Mail-Konfiguration und Vorlage
storage/         Lokale SQLite-Datenbank und Laufzeitdateien
tests/           Automatisierte PHP- und Python-Tests
install.sh       Installations- und Verwaltungswerkzeug
schema.sql       Datenbankschema
```

## Tests und Grenzen

Die Offline-Tests überprüfen Parser, Gerätebewertung, Endpunkte, Datenbanklogik und Sicherheitsfunktionen. Ausführung und notwendige Voraussetzungen stehen in [INSTALLATION.md](INSTALLATION.md#tests).

Die Checks ersetzen keine vollständige Hardware-, Firmware-, Verkabelungs- oder Sicherheitsprüfung. Die Unterstützung einzelner Cisco-Images und Telnet-Dialoge muss auf realer Hardware geprüft werden. Der Scanner führt lesende Diagnosen aus und repariert keine Gerätekonfiguration.

## Quellcode

[GitHub – NetLab Guardian](https://github.com/SirEiboeck/NetLab-Guardian)
