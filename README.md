# NetLab Guardian

Weboberfläche für Gerätebestand, Rack-Scans, Cisco-CLI-Prüfungen, Incidents und Benachrichtigungen. Der Webserver verwendet PHP/SQLite, der Gerätecheck Python/Netmiko und der Scan-Worker systemd.

## Ziel: Vorbereitungscheck für den Schulunterricht

NetLab Guardian prüft **Einsatzbereitschaft**, nicht die Härtung einer Schulnetzwerk-Infrastruktur. Es geht darum, ob Lehrkräfte vor einer Übung ein Gerät reparieren oder dessen Zugang klären müssen. *Kein Passwort*, *kein Enable-Secret* und eine offene VTY-Verbindung sind im Labor für sich genommen **kein Problem**. Ein grüner Status bedeutet **kein Befund in den ausgeführten Checks**, keine Garantie für alle möglichen Hardwarefunktionen oder die Integrität der gesamten Firmware.

Typische relevante Befunde: Gerät nicht erreichbar, gescheiterter Zugang mit den hinterlegten Kombinationen, grundlegend nicht nutzbare CLI, erkannte Hardware-Fehlzustände und Bootprobleme. Versionsabhängig verweigerte optionale Befehle gelten nicht als Defekt. Historische Logs können Hinweise liefern, beweisen aber keine aktuelle Störung.

### Gerätezustand und Konfigurierbarkeit (04.12.2026)

Die Geräteübersicht unterscheidet ohne DB-Migration sechs Gruppen: ohne bekannte Befunde,
Hardwareproblem, Zugangsdaten unbekannt/Enable fehlt, nicht erreichbar, Prüfung/Systemproblem
und nicht ausreichend geprüft. Die Gruppen im Donutdiagramm sind exklusiv; bei mehreren
Befunden hat ein Zugangs-/Systemblocker Vorrang. Hardwareprobleme werden zusätzlich separat
gezählt, auch wenn ein Zugangsproblem vorliegt. Die Geräteansicht und Inventarliste zeigen
beide Merkmale an; die Übersicht und die Filter verlinken auf die passenden Geräte.

`Konfigurierbar (CLI)` bedeutet: im letzten Scan bestätigte privilegierte EXEC-Sitzung und
auswertbares `show version`, ohne offene Zugangs- oder Systemblocker. Ein Hardwareproblem
allein sperrt diese Einstufung nicht. Der Scanner ändert keine Konfiguration und bestätigt
nicht den Konfigurationsmodus oder die physische Betriebssicherheit. Insbesondere bei
Lüfter-, Temperatur- und Netzteilproblemen entscheidet die Lehrkraft über die Freigabe.
Alte Einträge ohne aussagekräftiges Befehlsprotokoll benötigen einen neuen Scan.

Der CLI-Reader wartet auf den vollständigen `Hostname#`-Prompt als eigene Zeile am Ende der
Antwort. Der Hostname allein (etwa `Switch uptime is ...`) darf den Lesevorgang nicht beenden.
Fehlende einzelne Metadaten lösen gezielte `include`-/`begin`-Fallbacks aus; vorhandene
Werte aus `show version` werden wiederverwendet. Lizenzparser berücksichtigen auch getrennte
`Index`-/`License Name`-Blöcke und `License Level In Use`. Bei alten IOS-Images ohne
Lizenzdaten bleibt das Feld unbekannt, statt eine aktive Lizenz aus dem Dateinamen zu raten.

### Modellübergreifende Gerätedaten (Update 27.11.2026)

Die Inventarisierung ist **nicht** auf CISCO2901/K9 zugeschnitten. Sie verwendet
`show version`, `show inventory`, gezielte CLI-Fallbacks und den bestätigten EXEC-Prompt.
Der Parser versteht verschiedene IOS-, IOS-XE-, NX-OS- und IOS-XR-Ausgabeformate.
Eine Geräteklasse wird anhand
von erkennbaren Modellfamilien und Hardwarebezeichnungen zugeordnet, nicht
anhand des konfigurierten Hostnamens. Ohne belastbare Zuordnung bleibt sie
`Unbekannt`.

Fehlen nach diesen Quellen noch Felder, versucht der Scanner ausschließlich für die
fehlenden Felder kurze, gefilterte `show version | include ...`-Abfragen und gegebenenfalls
`show version | begin uptime` sowie `show system uptime`.
Die Filter werden nicht mehrfach wiederholt. Ein fehlender oder unbekannter
Befehl erzeugt keinen Hardware-Incident. Das angezeigte **System-Image** wird
nur aus einer tatsächlichen `System image file ...`-Angabe übernommen; eine
konfigurierte `BOOT`-Variable aus `show boot` ist kein Nachweis für das aktuell
laufende Image. Die bestehende Datenbank wird nicht neu angelegt.

### Mehrere Cisco-Plattformen

- Das Standardprofil verwendet `cisco_ios_telnet` und funktioniert mit unterstützten IOS-/IOS-XE-Telnetgeräten. Andere Netmiko-Treiber (z. B. `cisco_nxos` per SSH/Port 22) lassen sich bei Bedarf **pro Gerät in der JSON-Konfiguration** einstellen; sie wurden nicht pauschal für alle Geräte verifiziert.
- `show version` ist die Basisprüfung. Außerdem wird, wenn möglich, `show inventory` sowie ein Hardwarestatus über `show environment`, `show environment all`, `show env all` oder bei fehlenden Einzelzuständen über `show environment fan/power/temperature` bzw. `show env fan/power/temperature` gelesen. Alle weiteren Diagnosebefehle stammen ausschließlich aus `python_scripts/commands.py`. Alte `commands`-Felder im JSON werden ignoriert; die frühere SQLite-Befehlstabelle wird nicht mehr verwendet.
- Die Hardwareauswertung meldet eindeutige Fehlerzustände von Lüfter, Netzteil oder Temperatur; nicht bestückte Slots und unverbundene Netzwerkports sind **keine Fehler**.
- Unterschiedliche CLI-Syntax: eindeutig nicht unterstützte Befehle werden als *übersprungen* angezeigt, nicht als Gerätefehler. Scheitert die grundlegende `show version`-Prüfung, bleibt die Einsatzbereitschaft **nicht ausreichend geprüft**. Ältere Incidents zu nicht unterstützten Befehlen werden beim erneuten Durchlauf bereinigt, ohne alte Hardwarebefunde fälschlich aufzulösen.
- Unbekannte Telnet-Credentials bleiben ein Problem **nur dann, wenn damit der Zugriff auf die CLI scheitert**. Leere Credential-Listen sind erlaubt und werden mit einem leeren Anmeldeversuch geprüft. Der Scanner rät keine Passwörter und repariert keine Konfiguration.


## Telnet-Anmeldung

Die unter **Credentials** gespeicherten Paare werden nacheinander ausprobiert. Leere Benutzernamen und Passwörter sind erlaubt. Bei einer zurückgewiesenen Anmeldung wird die Telnet-Verbindung beendet und eine neue für die nächste Kombination aufgebaut. Auch ein unbekannter Login-Banner beendet den kompletten Versuch nicht mehr vorzeitig.

Cisco-Telnet verwendet direkt Netmikos `CiscoIosTelnet.telnet_login()`; es gibt keinen selbstgeschriebenen Anmeldedialog mehr. Netmiko erkennt `Username:`/`Password:` sowie Passwort-only-VTY. Ein direkter CLI-Prompt (VTY `no login`) oder ein Benutzerzugang ohne Passwort kann für Geräteprüfungen genutzt werden. Sobald die Diagnosebefehle erfolgreich sind, gilt das **nicht** als Warnung. Auch ein erfolgreich verwendetes leeres Passwort ist kein Fehler. Ein gesetztes `login` ohne VTY-Passwort oder ein fehlender lokaler Benutzer lässt sich nicht durch den Scanner reparieren.

**Wichtig:** Der Scanner probiert nur gespeicherte Paare, keine automatisch geratenen Passwörter. Ein offener Port 23 beweist keine Anmeldung.

### Korrektur: Anmeldung und Enable-Rechte getrennt (27. November 2026)

Ein erfolgreich geöffneter Telnet-/SSH-EXEC-Prompt und der Wechsel in den Privileged-EXEC-Modus (`#`) sind **zwei getrennte Prüfschritte**. Wenn ein gespeichertes Paar sich anmelden kann, aber `enable` fehlschlägt, wird dies als `enable_secret_rejected` gemeldet – **nicht** als falsch eingegebenes Login-Passwort. Innerhalb des laufenden Python-Checks werden weitere gespeicherte Anmeldepaare ausprobiert, denn ein anderer Benutzer kann bereits volle Rechte besitzen. Bei mehreren Passwörtern für denselben Benutzernamen probiert der PHP-Worker auch die späteren Varianten; ein bestätigter Login ohne `#` geht bei einem nachfolgenden abgelehnten Passwort nicht verloren.

Ein einzelner Verbindungs-/Banner-Timeout bei einer Anmeldekombination bricht die restlichen Kandidaten nicht mehr ab. Vollständig leere Zugangsdaten werden zuletzt getestet, damit alte Cisco-Telnet-Server nicht unnötig zuerst einen ungültigen leeren Login sehen. Geräte ohne Login funktionieren weiterhin, denn Netmiko erkennt deren bereits offenen EXEC-Prompt unabhängig vom übermittelten Testpaar. Ohne `#` werden weiterhin keine vollständigen Diagnosechecks behauptet. **Die gespeicherten Credential- und Enable-Secret-Tabellen werden nicht verändert.**

### Befehlsprotokoll und bestätigte Zugangsdaten (November 2026)

In der **Gerätedetailansicht** zeigt das Befehlsprotokoll den *letzten* ausgeführten Scan in Reihenfolge: `# show ...` (nach bestätigtem Privileged EXEC) gefolgt von `success`, `unrecognised command`, `output not parsable`, `nothing found`, `finding detected`, `permission denied`, `execution failed`. Auch erfolglose Fallbacks und nicht gesendete Folgekommandos bleiben sichtbar. Optionale Fehlschläge sind neutral gekennzeichnet und erzeugen keinen Incident. Das Protokoll enthält **keine Roh-CLI-Ausgaben, Telnet-Banner oder Passwörter**. Bei jeder gespeicherten neuen Prüfung wird es ersetzt; die bereits geöffnete Detailseite fragt es alle acht Sekunden erneut ab. Die letzten Ergebnisse liegen in `device.last_command_log` und `device.last_command_log_at`, die automatisch bei vorhandenen SQLite-Datenbanken ergänzt werden.

In der Admin-Geräteansicht stehen die bestätigten Zugänge **als reine Textzeilen** `username:pwd:enable-pwd`, ohne farbige Labels. `—` an dritter Stelle bedeutet: Beim letzten Scan wurde kein Enable-Passwort erfolgreich benötigt bzw. geprüft; daraus folgt **nicht**, dass es keines gibt. Das Enable-Secret wird nur über den Index des tatsächlich akzeptierten Eintrags zurückgemeldet und mit der separaten `enable_secret`-Tabelle abgeglichen. Der Wert selbst wird nicht in das Befehlsprotokoll geschrieben.

Die Cred-ID wandert jetzt verlustfrei von der Credential-Tabelle über Rack-Plan/PHP-Batch zu Python. Nur das tatsächlich verwendete, bestätigte Login wird als `device_credential` vermerkt. Bei VTY-*password-only* ist dabei **nur das Passwort** geprüft; ein übermittelter Benutzername ist nicht vom Gerät bestätigt. Bei `no login` oder Login ohne Passwortbestätigung entsteht keine Credential-Zuordnung. Bei gescheiterten Anmeldungen bleibt eine vorherige erfolgreiche Zuordnung als *zuletzt erfolgreich verwendet* bestehen.

Auf Cisco IOS/Telnet prüft die Sitzung zunächst einen echten EXEC-Prompt und deaktiviert Paging ohne zwingenden Command-Echo-Vergleich. Das optionale `terminal width 511` wird bei dieser Verbindung nicht mehr vorausgesetzt. Unterschiede in den Echo-/Prompt-Varianten des Simulators führen so nicht mehr automatisch zu einer gescheiterten Geräteverbindung. **Ohne validen EXEC-Prompt** wird jedoch weiterhin kein Befehl ausgeführt.

### Python-Prüfungen erweitern

Die zentrale Befehlsdatei ist [`python_scripts/commands.py`](python_scripts/commands.py).
Die Befehle, Regexe, Fallbacks, Zeitgrenzen und Fehlermeldungen werden mit
`@fallback_command` festgelegt. Eine kurze Anleitung steht in
[`python_scripts/COMMANDS.md`](python_scripts/COMMANDS.md).
Netmiko 4.8.0 ist die einzige direkt deklarierte Python-Abhängigkeit.
NAPALM und dessen Getter wurden entfernt. Frühere NAPALM-Befunde bleiben bis zur
manuellen Überprüfung bestehen; die Entfernung einer Prüfmethode ist kein Beweis
für die Behebung eines Defekts.

### Gefilterte CLI-Ausgaben und Timeouts

Das ungekürzte `show platform` kann auf älteren IOS-Images minutenlange
Register-/Speicherdumps erzeugen. Der Scanner ersetzt es deshalb durch
`show platform | include (Model|Chassis|PID|Serial)` und führt diese optionale
Abfrage **erst nach den wichtigeren Diagnosechecks** aus. Die Pipe-Variante ist
im Befehlsprotokoll sichtbar. `| include` schränkt die übertragene Ausgabe
stärker ein als `| section`, das zusammengehörige größere Blöcke liefert.
Die Filter funktionieren nur, soweit die jeweilige IOS-Version diese
Ausgabeform unterstützt; keine ungefilterte Ersatzabfrage.

`show version` bleibt vollständig. Seine Zeitgrenze beträgt 75 Sekunden,
kurze Metadaten-Fallbacks erhalten 20 Sekunden, Hardware-Fallbacks meist 30 Sekunden
und die gefilterte Plattformabfrage 60 Sekunden. Maßgeblich ist der jeweilige
`timeout`-Parameter in `commands.py`. Das PHP-Gesamtlimit pro Geräteprozess
liegt unabhängig davon zwischen 600 und 900 Sekunden.

Nach einem CLI-Timeout wird **derselbe Befehl nicht wiederholt**: Eine alte,
noch lesende Telnet-/SSH-Sitzung wird geschlossen. Einmalig wird für die
folgenden Diagnosebefehle **eine neue Verbindung mit erneuter `#`-Bestätigung**
geöffnet. Bei einem zweiten Timeout werden weitere CLI-Befehle zur Vermeidung
vermischt zugeordneter Ausgaben nicht mehr gesendet. Das Befehlsprotokoll
unterscheidet den tatsächlich abgelaufenen Befehl von den anschließend bewusst
nicht gesendeten Kommandos.

Ein Timeout kann auch an Paging (`--More--`), einer abweichenden
Prompt-Erkennung oder einem festhängenden Befehl liegen. Längere Wartezeit
ist daher keine Garantie für eine auswertbare Ausgabe. Optionales Scheitern
allein ist kein Hardwaredefekt. Bei fehlenden Ergebnissen wird keine
vollständige Gesundheitsprüfung behauptet.

**Wichtig bei Updates:** Bei Installation über ein vorhandenes Verzeichnis
siehe die Hinweise zum Entfernen alter Dateien und zur virtuellen Umgebung in [INSTALLATION.md](INSTALLATION.md).

**Hinweis zum Status:** Ein erfolgreich ausgeführter, aber fachlich nicht ausgewerteter Befehl erzeugt nicht automatisch einen neuen Gesundheitscheck und schließt insbesondere keine älteren Hardware-Incidents. Fehlende/gesperrte/abstürzende *optionale* CLI-Befehle sind nur Kompatibilitäts- oder Diagnosehinweise. Ein fehlerhaftes `show version` bleibt dagegen ein unvollständiger Basischeck.

Offline-Regressionstests: `python3 -m unittest discover -s tests -v`. Ein Live-Test mit Cisco-Hardware bzw. dem echten Telnet-Dialog ist weiterhin erforderlich, um gerätespezifische Antworten zu prüfen.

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

Im Ordner `tests/` liegen Offline-Tests für den Interpreter, die Credential-ID und das Befehlsprotokoll. Die vom Anwender separat gelieferten Cisco-Konfigurationsdateien sind nicht enthalten.

### Telnet-Login und Cisco-Enable

Unter **Zugangsdaten** werden Login-Paare (`Benutzername`, `Passwort`) und
**Enable-Secrets** in zwei eigenständigen Tabellen verwaltet. Beim Upgrade
werden bestehende Enable-Secrets einmalig aus der alten Credential-Spalte
übernommen. Zusätzliche Login-Passwörter stehen als Fallback zur Verfügung.
Es müssen keine kombinierten Benutzername/Enable-Passwort-Paare angelegt werden.

Vor jedem Diagnose-Scan wird **Privileged EXEC (`#`)** bestätigt. Wenn die Anmeldung
bei `>` endet, versucht der Scanner `enable`: mit den hinterlegten Enable-Secrets
oder (wenn keines gespeichert ist) auch ohne Passwort. Es werden nur dann Show-
Befehle ausgeführt, wenn `#` tatsächlich erreicht wurde. Gelingt das nicht,
bleibt die Gerätebereitschaft ungeprüft und es erscheint ein Zugangsproblem,
**kein erfundener Hardwaredefekt**. Ein nicht gesetztes Enable-Passwort ist
kein Problem, sofern `#` ohne Passwort erreicht werden kann.


### Anmeldungen und Enable-Secrets (Split v2)

Unter **Zugangsdaten** werden Login-Paare und Enable-Secrets in zwei getrennten Tabellen bearbeitet. Bei einem Rack-Check lädt PHP alle gespeicherten Enable-Secrets einmal als globalen Pool; Python verwendet sie nötigenfalls zum Wechsel nach `#`. Ohne gespeichertes Enable-Secret wird ein passwortloses `enable` versucht. `>` allein reicht nicht als erfolgreicher Scan.

**Cisco-Hinweis:** `enable secret` ist kein Telnet-Anmeldepasswort. Bei `line vty ...` mit `login local` muss mindestens ein gültiger lokaler `username` existieren. Ohne solchen Benutzer lässt sich die CLI nicht per Telnet erreichen, auch wenn ein Enable-Secret gesetzt ist.

## Bereitschaftsstatus, Einzel-Queue, Scan-Pool

Die drei Unterrichtsstatus, der ↻-Knopf im Rack und die einstellbare globale Scan-Parallelität sind in [QUEUE_UND_BEREITSCHAFT.md](QUEUE_UND_BEREITSCHAFT.md) dokumentiert.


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

### Telnet-Prompts und Inventar-Fehlalarme (01.12.2026)

- Der Telnet-Einstieg kann direkt in `Router#`, `Router>` oder `Router(config-if)#` erfolgen. Ein bestätigter `#`-EXEC-Prompt benötigt weder Login noch Enable. Im `>`-Modus wird Enable geprüft; bekannte Konfigurationsmodi werden vor lesenden Checks mit `end` sicher verlassen. Unbekannte Modi und `Password:` werden nicht als EXEC akzeptiert.
- Auch bei vorhandenen gespeicherten Zugängen wird ein passwortloses Telnet-Paar als **letzter** Kandidat geprüft. Nur wirklich bestätigte Passwörter werden einem Gerät zugeordnet.
- `show inventory` darf CPU-Prozesszeilen wie `47 ... Critical Bkgnd` nicht als Bauteilfehler auswerten. Nur gültige Cisco-Inventarstruktur erlaubt eine automatische Gesundheitsbewertung. Alte Incidents, die **eindeutig** genau durch diesen Prozesszeilen-Fehler entstanden sind, werden beim nächsten **gültigen** Gerätecheck gezielt erledigt. Andere ungeprüfte Hardwarebefunde bleiben bestehen.
- Aus dem sichtbaren Geräte-Befehlsprotokoll verschwinden nicht verwertbare, automatisch gewählte Fallbacks; die eigentliche Prüfauswertung, die Incident-Regeln und die in Python definierten Befehle sind davon unabhängig.

Offline-Regressionstests: `python -m unittest discover -s tests -v`. Der zusätzliche PHP-Test `php tests/test_issue_cleanup.php` benötigt `pdo_sqlite` und überspringt sich andernfalls.

### Lizenzinventar und Telnet-Start ohne Prompt (1. Dezember 2026)

NetLab Guardian fragt ab sofort auch die aktive **Cisco-Lizenz** ab. Im Geräteprofil werden **Lizenz, Lizenzart, Lizenzstatus und Lizenzgültigkeit** als automatische, nicht manuell veränderbare Inventardaten angezeigt. Beim Beispiel `show license` mit `Index 2 Feature: lanbase`, `License Type: Permanent`, `License State: Active, In Use` und `Period left: Life time` entsteht **LAN Base / Permanent / Active, In Use / Life time**. Das zusätzlich aufgelistete `lanlite` ohne laufende Lizenz wird nicht als aktives Lizenzpaket gespeichert. Unterstützung für `show license summary`, `show license right-to-use` und das aktive `License Level` in `show version` ist als Fallback vorhanden; unbekannte oder unklare Lizenzdaten erzeugen **keinen Incident**. Nicht nutzbare optionale Lizenz-Fallbacks erscheinen als neutrale Hinweise im Befehlsprotokoll. Nicht alle Cisco-Images melden alle vier Lizenzattribute.

Die SQLite-Gerätetabelle erhält vier neue TEXT-Spalten: `license_name`, `license_type`, `license_state`, `license_validity`. Der PHP-DB-Zugriff ergänzt diese Spalten bei älteren Installationen automatisch mit `ALTER TABLE` und bewahrt bestehende Geräte- und Zugangsdaten. Ein neuer Scan übernimmt nur erfolgreich erkannte Werte; wenn ein Gerät keine Lizenz meldet, wird aus einer leeren Ausgabe weder eine Lizenz erfunden noch ein Defekt abgeleitet. Bereits gespeicherte Lizenzwerte sind die **zuletzt erkannten** Werte und werden bei unvollständigen Scans nicht ungeprüft überschrieben.

Einige Telnet-Switches (z. B. das beschriebene Gerät 4) bleiben direkt nach dem Verbindungsaufbau stumm und zeigen erst nach dem ersten **Enter** ihren `Switch#`-Prompt. Der Cisco-Telnet-Treiber liest daher zuerst auf vorhandene Eingabeaufforderungen, wartet bei leerer Antwort kurz auf verspätete Meldungen und sendet **nur bei Stille oder ausdrücklich angefordertem Return** ein Aktivierungs-Enter. Ein bereits sichtbarer `Username:`-/`Password:`-Dialog wird nicht mit einer leeren Eingabe bestätigt. Danach bleibt Netmiko für den eigentlichen Login zuständig. Diese Änderung behebt einen plausiblen Grund für den Fehlalarm *Anmeldung nicht bestätigt*, muss aber an der echten Telnet-Umgebung überprüft werden.


### Einzelgeräte-Check, Metadaten-Fallback und parallele Telnet-Sitzungen (01.12.2026)

**Einzelgeräteprüfung:** Der ↻-Button erzeugt intern leere JSON-Overrides
als `stdClass`. Diese werden jetzt wie die normale Rack-Prüfung in PHP-Arrays
umgewandelt; andernfalls wurde die gültige Konfiguration fälschlich mit
„Die Einstellungen müssen ein JSON-Objekt sein“ zurückgewiesen. Ein neuer
PHP-Test prüft den Einzelgeräte- und Rack-Konfigurationspfad.

**Gerätedaten:** Falls Modell, Geräteklasse, Seriennummer oder System-Image
fehlen, versucht der Scanner zusätzliche gezielte, rein lesende Cisco-Pipe-
Abfragen (`show version | include Model`, `... | begin Switch Ports`,
`... | include cisco`, `... | include Processor` sowie den bestehenden
Image-Fallback). Nicht unterstützte Abfragen bleiben optional und erscheinen
nicht als Fehler im Anzeigeprotokoll. Zusätzliche explizite Modell-/Seriennummern-
Formate aus Inventar und Plattform werden erkannt. Inventarblöcke für Lüfter,
SFPs oder Netzteile werden niemals als Hauptgerät übernommen. Wenn das Image
keine belastbaren Modell- oder Image-Angaben liefert, bleiben die Felder leer.

**Telnet:** Ein offener EXEC-Prompt wird jetzt **mit derselben bereits
funktionierenden Verbindung** geprüft. Der automatische `exit`/Neuverbinden-
Schritt aus der Vorgängerversion ist abgeschaltet, da ein zusätzlicher
Verbindungsaufbau bei belegten/knappen VTY-Leitungen gerade den funktionierenden
Check verhindern konnte. Eine offene `no_login`-Sitzung ist weiterhin kein
Beleg dafür, dass gespeicherte Passwörter stimmen: Es wird **keine Credential-ID**
bestätigt. Andere PuTTY-Verbindungen werden nicht beendet. Bei einer
expliziten Meldung `All lines are busy` wird die VTY-Belegung erfasst und es
folgen keine weiteren Passwortversuche. Bei nur schweigendem Telnet wird
vorsichtig auf einen unbekannten Prompt/Timeout hingewiesen; Stille beweist
nicht, dass PuTTY die einzige Ursache war. Vor Ort mit `show users` und
`show line` sowie einem Scan bei offener/geschlossener PuTTY-Sitzung prüfen.

### Update 01.12.2026 – Hostname und fehlende Gerätedaten

- Nach einem **erfolgreichen** Gerätecheck wird der von der Cisco-CLI gelesene
  Hostname auch dann nach `device.hostname` übernommen, wenn der Datenbankeintrag
  schon existiert. Zusätzlich steht er weiter in `discovered_hostname`.
  Achtung: Ein manuell vergebener Alias wird bei einem erfolgreich erkannten
  anderen Cisco-Hostnamen überschrieben; bei fehlender/fehlgeschlagener CLI-
  Erkennung bleibt der vorhandene Name erhalten.
- Der EXEC-Prompt wird direkt nach bestätigtem `#` erfasst und als sichere
  Hostname-Quelle aufbewahrt, bevor optionale Befehle ggf. ein Timeout auslösen.
  Wenn der Prompt nicht lesbar ist, kann `show running-config | include ^hostname`
  die einzelne Hostname-Zeile liefern (kein vollständiger Konfigurationsdump).
- Laufzeit und tatsächlich geladenes Image werden bei fehlender Ausgabe
  zusätzlich über `show version | include uptime` und die vorhandenen kurzen
  `include`-Abfragen gesucht. Unbelegte Angaben bleiben leer; Boot-Variablen
  werden nicht als aktives Image ausgegeben.
- Die Zeile **Zuletzt verwendete Zugangsdaten** ist jetzt auch sichtbar, wenn
  noch keine Logins gespeichert sind. Unberechtigte Nutzer sehen keine
  Passwörter; die tatsächliche Zuordnung erfolgt nur nach bestätigtem Login.
- Die bestehende SQLite-Struktur wird weiterverwendet; kein neues DB-Feld und
  keine Datenlöschung notwendig. Nach Update einen neuen Einzelgeräte-Check
  für die betroffenen Switches starten.

### Korrektur der frühen Metadatenabfrage (01.12.2026)

Der Cisco-EXEC-Prompt wird in `session_preparation()` als bestätigter
`verified_login_prompt` gesichert und nicht durch spätere fehlgeschlagene
Prompt-Leseversuche überschrieben. Nach `show version` fragt der Scanner bei
fehlender Laufzeit sofort `show version | include uptime` ab, **bevor**
langsame Hardware-Kommandos folgen. Die kostenintensivere
`show version | begin uptime`-Abfrage wird nicht mehr automatisch benutzt.
Die bestehende PHP-Routine schreibt einen tatsächlich erkannten Hostnamen
auch auf alte Inventareinträge; leere Antworten werden niemals erfunden.


### Update: Hardwarebefunde und alte IOS-Images

Die Übersicht enthält einen separaten Hardwarebefund-Donut neben dem
exklusiven Hauptstatus. Die automatische Migration ergänzt
`software_feature_set` für feste IOS-Images (Cisco 2801/2800nm).
Bei erfolgreichem gefiltertem Versions-Fallback entsteht trotz eines
vorherigen `show version`-Timeouts kein zusätzlicher Ausführungs-Incident.
Nach einem Update betroffene Geräte erneut prüfen; bestehende Befunde bleiben
bis zu einer passenden Folgeprüfung erhalten.

### IP-/Port-Endpunkte und Hardwarewechsel (05.12.2026)

- Die Rack-Ansicht sortiert belegte Zeilen numerisch nach IP, bei gleicher IP nach Port. Die echte gespeicherte HE bleibt erhalten und wird an der Zeile angezeigt. Freie HE folgen danach; Geräte ohne HE stehen separat. Die graue Adresse neben dem Hostnamen zeigt abweichende Ports als `IP:Port` (IPv6 mit Klammern).
- `device.management_port` ist ein neues, automatisch migriertes Feld mit Standardwert 23. Ein Endpunkt besteht aus IP **und** Port. Das gilt auch für Queue, Login-Wiederholungen, Python-Ergebnisse, Einzelchecks, Incident-Bericht und neue Inventareinträge.
- Im Admin-JSON stehen Login-Zugangsdaten als `username`/`password` im Klartext; die interne Credential-ID wird nicht mehr angezeigt. Bestehende Paare werden beim Prüflauf wieder ihren DB-IDs zugeordnet. Temporär geänderte Paare werden nicht als neue DB-Credentials gespeichert. Enable-Secrets stammen wie bisher aus dem getrennten DB-Pool. Viewer sehen das JSON nicht. Klartext nur über eine vertrauenswürdige HTTPS-Verbindung öffnen; nicht in Screenshots oder Support-Logs kopieren.
- `devices` ist jetzt eine Liste von Ein-Adress-Objekten. Das alte IP-Map-Format bleibt akzeptiert, kann aber keine gleiche IP mehrfach abbilden. `Port` ist als Alias für `port` zulässig. Exakt gleiche Endpunkte werden abgelehnt. Explizit eingetragene neue Endpunkte werden auch über **Nur Geräte prüfen** versucht und bei erreichbarem Port vorläufig inventarisiert. Bereits einem anderen Rack zugeordnete explizite Endpunkte werden nicht verschoben. Dauerhafte Prüfausschlüsse gelten pro Endpunkt.

Beispiel für einen GNS3-Check (gültiges JSON, keine YAML-Syntax):

```json
{
  "devices": [
    {"10.78.2.1": {"port": 5001}},
    {"10.78.2.1": {"port": 5002}},
    {"10.78.2.3": {}}
  ]
}
```

In der Weboberfläche sind `credentials`, `defaults` und `discover` optional; fehlen sie, werden gespeicherte Zugangsdaten/Befehle, Telnet-Port 23 und kein zusätzlicher Scanbereich verwendet. Der Editor enthält die tatsächlichen Standardwerte und den zum Rack gehörenden Scanbereich zur Bearbeitung. `discover.ranges` wird nur bei **IP-Scan + Prüfen** zusätzlich zum expliziten Geräteblock verwendet. Ein `defaults.port` gilt für alle Einträge ohne eigenen Port und den zusätzlichen IP-Scan. Der Anschluss in GNS3 muss einen unterstützten Telnet-/SSH-CLI-Zugang anbieten.

Wenn eine bestätigte CLI-Inventarisierung eine gültige andere Seriennummer liefert, archiviert die Datenbank das alte Gerät und erstellt einen neuen Datensatz mit der bisherigen Adresse, dem Port und der HE. Alte Befunde, Notizen und Zugangsdaten-Zuordnungen werden nicht auf die neue Hardware kopiert. Archivierte Incidents sind weiterhin unter „Alle“ sichtbar, zählen aber nicht mehr als aktuelle offene Befunde. Eine bereits bekannte archivierte Seriennummer wird beim Wiedereinbau wieder aktiviert. Leere/ungültige Seriennummern lösen keinen Austausch aus; bei einer Seriennummer, die bereits einem anderen aktiven Gerät zugeordnet ist, wird ein Identitätskonflikt gemeldet, ohne das fremde Gerät zu verschieben. Geräte ohne verlässliche eindeutige Seriennummer bleiben anhand ihrer Endpunkte unterscheidbar.

**Upgrade:** laufende Prüfaufträge vor dem Update abschließen oder abbrechen, Datenbank `storage/inventory.sqlite` sichern und das neue Paket über dem vorhandenen Projekt entpacken. `sudo bash install.sh` ausführen; die Datenbankmigration ergänzt den Port und lässt bestehende Inventar- und Incident-Daten bestehen. Aufträge aus der alten Version mit abweichenden Ports sollten nicht übernommen werden. Der Installer startet den Worker neu.

**Regressionstests:** `php tests/test_rack_options.php`, `php tests/test_device_endpoints.php` (PDO_SQLite erforderlich) und `python -m unittest discover -s tests -p 'test_*.py'` ausführen.
