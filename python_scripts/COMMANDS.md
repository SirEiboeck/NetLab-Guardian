# Diagnosebefehle entwickeln

Zurück zur [Projektübersicht](../README.md).

## Neue Prüfungen hinzufügen

Alle Befehle und Fallbacks stehen in `commands.py`. Für einen neuen allgemeinen
Check eine Funktion mit einem oder mehreren `@fallback_command`-Decorators
hinzufügen und die Funktion in `CHECKS` eintragen. An der Website und am
CommandRunner muss dafür nichts geändert werden.

```python
@fallback_command(fallback_id=1, command='show run | include hostname', regex=r'^hostname (.+)$', timeout=20, use_fallback=False, throw_error=False)
@fallback_command(fallback_id=0, command='show running-config | include ^hostname', regex=r'^hostname (.+)$', timeout=20, use_fallback=True, throw_error=False)
def get_device_hostname(fallback_id, command_output):
    if command_output is None:
        return None, 'Kein Hostname gefunden', NOT_FOUND
    return command_output, 'Hostname gefunden', SUCCESS
```

Dieser Hostname-Check ist bereits vorhanden. Er wird nur benötigt, wenn weder
`show version` noch der bestätigte EXEC-Prompt einen Hostnamen liefern.

Beispiel für einen expliziten Wechsel bei einer bereits empfangenen CLI-Antwort:

```python
@fallback_command(fallback_id=1, command='show bootvar', use_fallback=False)
@fallback_command(fallback_id=0, command='show boot', use_fallback=True)
def check_boot_example(fallback_id, command_output):
    if not command_output or 'boot' not in command_output.lower():
        return None, 'Bootformat passt nicht', NEXT_FALLBACK
    return command_output, 'Bootdaten gefunden', SUCCESS
```

Die Konstanten `SUCCESS`, `NOT_FOUND`, `FAILED` und `NEXT_FALLBACK` stammen
alle aus `command_runner.py`. Die Auswertung selbst gehört direkt in die
jeweilige dekorierte Funktion. `finding_issues()` formatiert lediglich erkannte
Befunde für die bestehende Datenbank; es führt keine gerätespezifische Prüfung aus.

## Parameter

| Parameter | Bedeutung |
| --- | --- |
| `fallback_id` | Eindeutige, nichtnegative ID innerhalb der Funktion. Kleinste zuerst; Lücken erlaubt. |
| `command` | Einzelner lesender Cisco-Show-Befehl. |
| `regex` | Optional. Erstes Suchergebnis, Gruppe 1 (oder kompletter Treffer, wenn keine Gruppe existiert). Mehrzeilige Suche; `None` liefert die komplette Ausgabe. |
| `timeout` | Sekunden bis zum CLI-Prompt, 1–300; Standard 75. Login/Enable/Reconnect haben eigene Zeitgrenzen. |
| `use_fallback` | `True`: bei Fehlschlag nächste Variante; `False`: Kette endet. Bei Erfolg endet sie immer. |
| `throw_error` | `True`: endgültig gescheiterte Variante erzeugt einen Website-Incident; `False`: nur neutraler Protokollhinweis. Erfolgreicher Fallback erzeugt keinen Fehler wegen voriger Versuche. |
| `info` | Optionaler Hinweis, z. B. Cisco-Modell/OS, im Protokoll. |

Die Funktion liefert `(wert, meldung, status)`. `SUCCESS` beendet die Kette;
`NEXT_FALLBACK` fordert aus der Auswertung explizit die nächste Variante an.
`NOT_FOUND` und `FAILED` lösen ebenfalls einen Fallback aus, sofern `use_fallback=True`.
Bei `NEXT_FALLBACK` werden Rückgabewert und etwaige Befunde der verworfenen Variante
ignoriert; die Meldung wird als `not_parsable` protokolliert. Ist kein Fallback
erlaubt oder vorhanden, endet die Prüfung nach den normalen `throw_error`-Regeln. Bei leerer Ausgabe
oder fehlendem Regex-Treffer wird `None` an die Funktion übergeben. Ungültige
CLI-Befehle, fehlende Berechtigung und Timeouts werden bereits zentral abgefangen;
die Callback-Funktion wird dafür nicht aufgerufen. Ausnahmen im Callback werden
als Auswertungsfehler protokolliert. Keine Passwörter oder ungekürzten CLI-Ausgaben
in Meldungen zurückgeben.

`throw_error` bezieht sich auf den endgültigen Ausführungs-/Auswertungsfehler;
echte Hardwarebefunde aus den dekorierten Prüfungen werden unabhängig davon als Incidents
übernommen. Die letzte tatsächlich versuchte Variante entscheidet. Der Incident
verwendet den Primärbefehl als stabile ID, die Details nennen den gescheiterten
Befehl. Das Protokoll zeigt alle versuchten Varianten mit ihrem jeweiligen Status.
Gleiche CLI-Befehle werden pro Scan nur einmal gesendet; eine weitere Auswertung
verwendet das vorhandene Ergebnis (der erste Timeout gilt).

## Aufbau

- `main.py`: Rack-JSON in Geräteoptionen umwandeln, JSON-Ein-/Ausgabe.
- `pool_manager.py`: parallele Geräteprüfungen.
- `network_device.py`: Login, Credentials, Netmiko-Sitzung, Enable und Reconnect.
- `commands.py`: alle Befehle, Fallbacks, Cisco-Auswertungen (auch Lizenzdaten) und Scan-Reihenfolge.
- `command_runner.py`: gemeinsame Decorator-, Ausführungs- und Fehlerlogik.
- `diagnose_login.py`: eigenständiger manueller Login-Einzeltest (optional).

`CHECKS` enthält alle allgemeinen Zusatzprüfungen, einschließlich Boot-, Log- und
Prozessprüfungen. Sie laufen automatisch. `show version`, Inventar, Umgebung und
fehlende Metadaten werden ebenfalls automatisch abgefragt. Alte `commands`-Felder
in JSON werden ignoriert. Für
zusätzliche Inventarfelder ist die entsprechende Zuordnung in `commands.py`
und bei neuen Datenbankfeldern auch die PHP-Schnittstelle anzupassen.

## Grenzen

Die PHP-Geräteprüfung hat ein separates Gesamtlimit von 600–900 Sekunden im
Queue-Worker. Nach zwei CLI-Timeouts wird keine weitere Sitzung geöffnet;
nicht gesendete Befehle werden entsprechend markiert. Nicht ausgewertete
Hardwarebefunde werden nicht automatisch geschlossen. Ein offener oder
passwortloser, funktionsfähiger EXEC-Zugang ist kein Defekt. Die CLI-Prüfung
ersetzt keinen vollständigen Firmware-Integritäts- oder Hardwaretest.

Tests vom Projektverzeichnis aus: `python_scripts/.venv/bin/python -m unittest discover -s tests -p 'test_*.py' -v`. Weitere Hinweise stehen in [INSTALLATION.md](../INSTALLATION.md#tests).


## Metadaten und alternative Cisco-Ausgabeformate

`show version` wird einmal gelesen. Nur fehlende Werte führen zu gezielten
Abfragen wie `show version | include uptime`, `show version | include Uptime`,
`show version | begin uptime` (späterer Fallback), `show version | include Version` oder
`show version | include Serial`. Die Dekoratoren und Parser stehen in
`commands.py`; das erfolgreiche Ergebnis aus bereits gelesenen Ausgaben wird
weiterverwendet. Bei `show license` sind `Index ... Feature:` und getrennte
`Index`-/`License Name:`-Zeilen zulässig. Keine Lizenzdaten bedeuten nicht,
dass das Gerät defekt ist.

Wenn die Sammelabfrage keinen Lüfter-, Temperatur- oder Netzteilzustand enthält,
versucht die jeweilige Einzelprüfung passende `show environment ...`- und
`show env ...`-Varianten. Die Hardware- und CLI-Statusmerkmale bleiben getrennt.


## Versions-Fallback und ältere IOS-Router

Falls `show version` scheitert, bestätigen `show version | include Software`
oder `show version | include uptime` eine weiterhin funktionierende CLI. Der
Timeout bleibt im Protokoll; nur wenn die ganze Basisprüfkette scheitert,
entsteht ein Ausführungs-Incident. Ohne auswertbaren Neustartgrund wird ein
alter Neustartbefund nicht automatisch aufgelöst.

`get_device_feature_set()` erkennt feste Feature-Sets aus der System-Image-Zeile
oder dem laufenden IOS-Banner (`show version | include image`, `show version |
include Software`, `show version | include Cisco IOS`). Cisco 2801 und 2811
verwenden u. a. `c2801-*` bzw. `c2800nm-*`; Cisco 2901/K9 verwendet `c2900-*`,
Catalyst 2960-X `c2960x-*`. Universal-Images werden als solche angezeigt;
beim bestätigten Catalyst-PID `WS-C2960X-...-L/-LL` wird zusätzlich das laut Cisco
hardwaregebundene Feature-Set LAN Base/LAN Lite angezeigt. Lizenzart, Status
und Gültigkeit werden nicht aus dem Modell oder Image geraten.

Für erkannte feste 2800er-Images mit IOS 12.4 vor 12.4(15) entfällt die moderne
Lizenzabfrage. Der technische Befund wird aus dem laufenden Image und der Firmware ermittelt, nicht als Nachweis einer gültigen Lizenz. Bei neueren 2800er-Images wird `show license feature` ausgewertet. Für ISR G2 und Catalyst werden `show license`, `show license
summary`, `show license detail`, `show license all`, die Right-to-Use-Varianten
und die Versions-Fallbacks ausgewertet. Aktive Pakete werden aus den Antworten
paketweise zusammengeführt; `Next reboot` und `Not in Use` werden nicht als
aktive Lizenz übernommen. Die vier vorhandenen Lizenzfelder enthalten bei
mehreren Paketen Werte in derselben Reihenfolge, getrennt durch ` | `;
`—` bezeichnet ein nicht ermitteltes Feld. Die vorhandene Grenze von 120 Zeichen
pro Feld bleibt bestehen. Kein neues DB-Schema ist erforderlich.

Cisco-Referenzen: [ISR Software Activation](https://www.cisco.com/c/en/us/td/docs/routers/access/sw_activation/SA_on_ISR.html),
[Catalyst 2960-X FAQ](https://www.cisco.com/c/en/us/products/collateral/switches/catalyst-2960-x-series-switches/qa_c67-728348.html),
[Catalyst 2960-X Licensing](https://www.cisco.com/c/en/us/td/docs/switches/lan/catalyst2960x/software/15_2_7_e/configuration_guide/b_1527e_consolidated_2960x_cg/dna_sa-licensing_2k_1527e.html).

## Zeitgrenzen und sichere Auswertung

Die Zeitgrenzen werden in `commands.py` definiert. `show version` hat 75 Sekunden; kurze Metadaten-Fallbacks typischerweise 20 Sekunden. `show platform` wird durch die Netzwerklogik auf `show platform | include (Model|Chassis|PID|Serial)` begrenzt (60 Sekunden), ohne ungefilterten Ersatz. Hostname und Laufzeit werden möglichst früh vor optionalen Hardwareabfragen erfasst. Nach einem CLI-Timeout wird der abgelaufene Befehl nicht wiederholt; für nachfolgende Checks wird einmal eine neue Verbindung mit bestätigtem `#` aufgebaut. Nach einem zweiten Timeout werden keine weiteren CLI-Befehle gesendet.

Nur eindeutige fachliche Befunde als Hardwarefehler melden; fehlende optionale Metadaten oder nicht unterstützte Befehle bleiben neutral. Tests mit simulierten CLI-Antworten ersetzen keine Prüfung an realen Geräten.
