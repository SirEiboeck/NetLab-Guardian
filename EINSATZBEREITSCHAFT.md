# Einsatzbereitschafts-Modus – fachliche Einordnung

**Ziel:** Vor Schulstunden feststellen, ob Geräte benutzbar sind bzw. die Lehrkraft vorher eingreifen muss. Kein Security-Audit.

| Befund | Erwartete Bewertung |
| --- | --- |
| CLI per Telnet `no login` nutzbar | Kein Problem |
| Login mit leerem Passwort funktioniert | Kein Problem |
| Enable-Passwort nicht gesetzt; `enable` erreicht trotzdem `#` | Kein Problem |
| `#` nicht erreichbar | CLI-Prüfung unvollständig; Zugang für die Lehrkraft klären |
| Alle gespeicherten Logins scheitern bei aktivem Login | Lehrkraft muss Zugang klären |
| Port nicht erreichbar | Erreichbarkeit prüfen; bei Discovery wird eine inaktive IP nicht registriert |
| IOS-/IOS-XE-/NX-OS-Kommando fehlt (andere Syntax) | Überspringen, **kein** Geräte-Defekt |
| `show version` liefert keine gültige CLI-Antwort | Unvollständig geprüft, kein erfundener Firmwaredefekt |
| Aktive Lüfter-, Netzteil- oder Temperaturfehler | Hinweis auf echten Hardwaremangel |
| Nur historische Reload-/Logging-Meldung | Hinweis, nicht automatisch Beleg eines aktuellen Defekts |
| Leerer Port/Interface `down`, ohne angeschlossenen Partner | Kein Geräte-Defekt |

## Umsetzung

- `python_scripts/commands.py`: Auswertung unabhängig von Passwortpflicht, `cli_accessible` getrennt von `authenticated`; Basisprüfung `show version`, optionale Inventar- und Hardwarebefehle.
- `python_scripts/commands.py`: Verschiedene Cisco-Syntaxen für `show environment`/`show environment all`/`show env all` sowie NX-OS-Teilabfragen; unbekannte Befehle überspringen, fehlende Basisdiagnose als `Grundprüfung nicht abgeschlossen` kennzeichnen.
- `app/Checks/IncidentResults.php` und `app/Database/db_internal_api.php`: korrektes Handling übersprungener Befehle. Die Hardwarebefunde eines nicht ausgewerteten Befehls werden **nicht** automatisch geschlossen; alte `unsupported_command`-Incidents werden gezielt bereinigt.
- `app/Checks/Configuration.php`: Scan auch ohne hinterlegte Credentials erlaubt, z. B. für VTY `no login`.
- Live-Registrierung während laufendem IP-Scan der Vorversion bleibt erhalten. Die automatisch vergebene HE ist vorläufig.

## Grenzen

- Ein erfolgreiches `show version` beweist, dass das Gerät ein laufendes IOS-/NX-OS-System mit funktionierender CLI meldet; es ist kein umfassender Flash-/Firmware-Integritätstest.
- Der Scanner testet **nicht** jedes Interface, jede Übung oder die gesamte Verkabelung. Inaktive Ports sind daher kein Grund für Incidents.
- Mit Netmiko müssen Transport und Gerätetreiber zum Modell passen. Der Standard ist Cisco IOS/IOS XE **Telnet** (Port 23). Für NX-OS per SSH muss ein passender Gerätetyp und Port 22 explizit eingestellt werden; keine automatische Treiber- oder Protokollerkennung.
- Die Regex-Auswertung erkennt klar formulierte Fehler. Netmiko liest die CLI-Ausgaben; die zentralen Fallbacks berücksichtigen verschiedene Cisco-Syntaxen. Nicht jedes Image liefert dieselben Hardwaredaten. Reale Geräteausgaben sind für gezielte Erweiterungen nötig.
- Show-Abfragen erfolgen nur nach bestätigtem Privileged-EXEC-Prompt `#`. Das reine `>` ist keine vollständige Geräteprüfung.
- Das extrem umfangreiche `show platform` wird nur als gefilterte Pipe-Abfrage ausgeführt. Bei Timeout nicht erneut senden.
- `show environment all` kann im Einzelfall fehlen; der Scanner probiert passende Fallbacks. Ein nicht unterstützter Befehl ist kein Hinweis auf eine Störung.

## Tests

```sh
python -m unittest discover -s tests -p 'test_*.py' -v
```

Echte Cisco-Geräte und alle Netmiko-Telnet-Dialogvarianten sind in dieser Umgebung nicht verfügbar; nur Offline-Tests wurden ausgeführt.

## Langsame ältere Cisco-Images (November 2026)

Die einzelnen CLI-Zeitgrenzen stehen in `commands.py`; `show version` hat 75 Sekunden
und die gefilterte Plattformabfrage 60 Sekunden. Das PHP-Gesamtlimit pro Geräteprozess
liegt bei 600 bis 900 Sekunden.
Ein verzögerter einzelner Befehl wird nicht wiederholt: Nach Timeout versucht
der Scanner **einmalig** eine neue Verbindung für die restlichen Abfragen.
Nach einem zweiten Timeout bleibt die Sitzung gesperrt. Logs unterscheiden
Timeout von nicht gesendeten Folgekommandos. Optionales Timeout bedeutet
nicht automatisch defekte Hardware.

### Modellübergreifende Metadaten (27.11.2026)

- IOS, IOS XE, NX-OS und häufige IOS-XR-`show version`-Formate werden ausgewertet;
  kein bestimmtes Modell wird vorausgesetzt.
- Gezielte CLI-Fallbacks können fehlende Laufzeitinformationen liefern; die
  ausgelesene Chassis-Modellfamilie kann `device_type` als Router/Switch
  vervollständigen. Unbekannte Typen bleiben unbestimmt.
- Nur bei tatsächlich fehlenden Feldern: gezielte Cisco-Pipe-Filter und bei
  NX-OS optional `show system uptime`. `show boot`-Variablen sind keine
  bestätigten aktiven System-Images.
- Ein nicht unterstützter Fallback ist kein Defekt und erscheint als neutraler Hinweis im Befehlsprotokoll.
- Die lange Credentials-Bezeichnung in der Gerätedetail-Tabelle darf jetzt
  umbrechen, statt die Wertespalte zu überdecken.

### Zusatz vom 1. Dezember 2026: Lizenz und stiller Telnet-Start

- Lizenzfelder `license_name`, `license_type`, `license_state`, `license_validity` werden automatisch zur SQLite-DB migriert und in der Geräteansicht dargestellt.
- `show license` sowie modellabhängige Fallbacks werden ohne zusätzliche Lizenzerkennungs-Incidents ausgeführt. Nur nachgewiesen genutzte Lizenzen werden aus `show license` übernommen.
- Bei zunächst komplett leerer Telnet-Antwort wird ein Aktivierungs-Return gesendet. Login-Dialoge mit vorhandenem `Username:` oder `Password:` erhalten kein ungefragtes leeres Return.
- Offline-Tests ersetzen keinen Live-Test gegen Device 4; der konkrete Switch muss nach dem Update erneut geprüft werden.


## Offener EXEC-Prompt und belegte VTY-Leitungen

Bei `Switch#`/`Switch>` ohne Login-Dialog wird die **erste funktionierende
Telnet-Sitzung weiterverwendet**. Der zusätzliche automatische Logout/
Neuaufbau der vorherigen Version wurde wegen begrenzter Cisco-VTY-Sitzungen
entfernt. Eine Verbindung ohne Login-Dialog bestätigt keine gespeicherten
Credentials. Bei expliziter VTY-busy-Meldung wird ein eigener Transportbefund
ausgegeben, bei stillem Prompt nur die Möglichkeit eines Kapazitäts-/Timeout-
Problems genannt. Andere Benutzerverbindungen werden nicht geschlossen.

Der ↻-Einzelgerätecheck ist gegen die bislang fehlerhafte Umwandlung von
JSON-`{}` nach PHP-`stdClass` abgesichert. Zusätzliche Modell-, Seriennummer-
und Image-Fallbacks sind lesend; fehlende Daten bleiben leer.

## Ergänzung 01.12.2026: Bestandsnamen und CLI-Metadaten

Ein gültig erkannter Cisco-Hostname aktualisiert `hostname` und
`discovered_hostname` auch bei einem schon angelegten Inventareintrag.
Manuelle Inventar-Aliasnamen sind dabei nicht geschützt; ohne CLI-Beweis
bleiben bestehende Namen unverändert. Der Scanner sichert einen validierten
EXEC-Prompt bereits vor optionalen Zusatzabfragen. Der kurze Filter
`show version | include uptime` wird nun bei fehlender Laufzeit **direkt
nach** `show version` abgesetzt, bevor andere Prüfungen die Sitzung stören
können. `show version | begin uptime` wird wieder nur als später Laufzeit-Fallback versucht;
wenn das Image keine Laufzeit ausgibt, wird weiterhin nichts erfunden. Die Zugangsdaten-Zeile
erscheint auch ohne gespeicherte Credentials, ohne Passwörter an Viewer zu
zeigen.


## Gerätegruppen (04.12.2026)

Die technische Konfigurierbarkeit (`can_config`) wird separat vom Zustand
(`status`) und dem Hardwarebefund (`hardware_problem`) berechnet.
Ein nicht erreichbares Gerät, fehlende Credentials bzw. Enable-Rechte oder
Systemprobleme blockieren die Einstufung. Hardwarebefunde allein verhindern
nicht die technische CLI-Nutzbarkeit, müssen aber vor der Verwendung von der
Lehrkraft beurteilt werden. Die Einstufung nutzt das letzte Befehlsprotokoll
und offene Incidents; kein DB-Schemawechsel. Es werden ausschließlich lesende
Diagnosen ausgeführt; Schreibrechte und vollständige Firmwareintegrität sind
nicht nachgewiesen. Fehlende optionale Metadaten sind keine Defekte.

Die CLI erwartet den vollständigen, alleinstehenden EXEC-Prompt am Antwortende,
nicht bloß den Hostnamen. Die Laufzeitzeile darf daher nicht mehr als Prompt
missverstanden werden. Die Korrektur ist offline mit simulierten Antworten
getestet, aber noch nicht an physischen Geräten bestätigt.

### Konsistente Prüfresultate

Prüfzeitpunkt, Befehlsprotokoll, bestätigte Anmeldeart, Credential-Zuordnung und automatische Incidents werden gemeinsam gespeichert. Die SQLite-Transaktion erwirbt die Schreibsperre vor dem Lesen alter Incidents. Interne Scanfehler und harte Zeitlimits sind Prüfbefunde, keine bestätigten Hardwarefehler; der nächste erfolgreich ausgewertete Scan kann sie schließen. Unbelegte IPs werden dadurch nicht registriert. Die Anmeldeart `no_login` bedeutet bestätigten CLI-Zugang ohne Login-Dialog, nicht fehlende Credentials. Das Feld `last_authentication_method` wird automatisch ergänzt. Alte widersprüchliche Einträge werden durch erneute Einzelprüfung aktualisiert.


### Unabhängige Hardwarezählung und IOS Feature Set

Der Hauptstatus bleibt exklusiv (ein Segment pro Gerät). Das separate
Hardwarediagramm zählt jedes Gerät mit mindestens einem offenen
Hardwarebefund genau einmal, auch wenn zugleich ein System- oder
Zugangsproblem vorliegt. Geräte ohne offenen Hardwarebefund sind nicht
automatisch hardwaregeprüft. Der Link führt zur vollständigen Hardwareliste.
Die Dashboard-Zähler aktualisieren sich nach einem Scan.

Ein Timeout von `show version` bleibt sichtbar, führt bei erfolgreichem
gefiltertem Versions-Fallback aber nicht mehr zu einem Ausführungs-Incident.
Der CLI-Zugang ist damit bestätigt, nicht die tatsächliche Schreibbarkeit
oder Firmwareintegrität. Bestehende Neustartbefunde bleiben erhalten, solange
der Neustartgrund nicht erneut ausgewertet wurde.

Das Feld `software_feature_set` wird automatisch migriert. Bei älteren
2801/2800nm-Images zeigt es beispielsweise Advanced Enterprise Services an.
Lizenzzustand und -gültigkeit werden nicht aus dem Image abgeleitet.
