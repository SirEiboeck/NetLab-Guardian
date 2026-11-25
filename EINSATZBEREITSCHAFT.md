# Einsatzbereitschafts-Modus – fachliche Einordnung

**Ziel:** Vor Schulstunden feststellen, ob Geräte benutzbar sind bzw. die Lehrkraft vorher eingreifen muss. Kein Security-Audit.

| Befund | Erwartete Bewertung |
| --- | --- |
| CLI per Telnet `no login` nutzbar | Kein Problem |
| Login mit leerem Passwort funktioniert | Kein Problem |
| `enable` fehlt, alle Checks laufen trotzdem | Kein Problem |
| Alle gespeicherten Logins scheitern bei aktivem Login | Lehrkraft muss Zugang klären |
| Port nicht erreichbar | Erreichbarkeit prüfen; bei Discovery wird eine inaktive IP nicht registriert |
| IOS-/IOS-XE-/NX-OS-Kommando fehlt (andere Syntax) | Überspringen, **kein** Geräte-Defekt |
| `show version` liefert keine gültige CLI-Antwort | Unvollständig geprüft, kein erfundener Firmwaredefekt |
| Aktive Lüfter-, Netzteil- oder Temperaturfehler | Hinweis auf echten Hardwaremangel |
| Nur historische Reload-/Logging-Meldung | Hinweis, nicht automatisch Beleg eines aktuellen Defekts |
| Leerer Port/Interface `down`, ohne angeschlossenen Partner | Kein Geräte-Defekt |

## Umsetzung

- `python_scripts/device_checker.py`: Auswertung unabhängig von Passwortpflicht, `cli_accessible` getrennt von `authenticated`; Basisprüfung `show version`, optionale Inventar- und Hardwarebefehle.
- `python_scripts/data_interpreter.py`: Verschiedene Cisco-Syntaxen für `show environment`/`show environment all`; unbekannte Befehle überspringen, fehlende Basisdiagnose als `Grundprüfung nicht abgeschlossen` kennzeichnen.
- `app/Checks/IncidentResults.php` und `app/Database/db_internal_api.php`: korrektes Handling übersprungener Befehle. Die Hardwarebefunde eines nicht ausgewerteten Befehls werden **nicht** automatisch geschlossen; alte `unsupported_command`-Incidents werden gezielt bereinigt.
- `app/Checks/Configuration.php`: Scan auch ohne hinterlegte Credentials erlaubt, z. B. für VTY `no login`.
- Live-Registrierung während laufendem IP-Scan der Vorversion bleibt erhalten. Die automatisch vergebene HE ist vorläufig.

## Grenzen

- Ein erfolgreiches `show version` beweist, dass das Gerät ein laufendes IOS-/NX-OS-System mit funktionierender CLI meldet; es ist kein umfassender Flash-/Firmware-Integritätstest.
- Der Scanner testet **nicht** jedes Interface, jede Übung oder die gesamte Verkabelung. Inaktive Ports sind daher kein Grund für Incidents.
- Mit Netmiko müssen Transport und Gerätetreiber zum Modell passen. Der Standard ist Cisco IOS/IOS XE **Telnet** (Port 23). Für NX-OS per SSH muss ein passender Gerätetyp und Port 22 explizit eingestellt werden; keine automatische Treiber- oder Protokollerkennung.
- Die Regex-Auswertung erkennt klar formulierte Fehler. Plattformspezifische Meldungen können weitere Muster erfordern, die anhand echter Geräteausgaben erweitert werden sollten.
- `show environment all` kann im Einzelfall fehlen; ein nicht unterstützter Befehl ist kein Hinweis auf eine Störung.

## Tests

```sh
python -m unittest discover -s tests -p 'test_*.py' -v
php tests/live_scan_smoke.php  # benötigt PHP pdo_sqlite
```

Echte Cisco-Geräte und alle Netmiko-Telnet-Dialogvarianten sind in dieser Umgebung nicht verfügbar; nur Offline-Tests wurden ausgeführt.
