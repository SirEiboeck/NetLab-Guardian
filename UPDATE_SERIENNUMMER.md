# Korrektur: Seriennummer und Geräteklasse

Diese Version basiert auf NetLab_Guardian_Commands_Python_Update.zip. Sie setzt den zuvor hinzugefügten globalen GNS3-Modus vollständig zurück. Es gibt keine eigene GNS3-Anzeige, keinen GNS3-Schalter und kein neues GNS3-Feld im Schema. Seriennummern werden wie ursprünglich in `device.serial_number` gespeichert. Die eindeutige Geräteidentität und die Behandlung von Gerätewechseln bleiben erhalten.

## Bestehende Installation aktualisieren

1. Laufende Scans beenden und die Datenbank sichern. Die vorhandene Datenbank, lokale Konfiguration und Zugangsdaten nicht durch Dateien einer anderen Installation ersetzen.
2. Die Dateien des Korrektur-Patches im Projektverzeichnis entpacken und überschreiben (enthält auch die zurückgesetzten Dateien des vorherigen Patches).
3. Die beiden nicht mehr benötigten Dateien des alten Patches im Projektverzeichnis löschen:

   ```bash
   rm -f app/Support/gns3_mode.php tests/test_gns3_mode.php
   ```

4. Scan-Worker neu starten, sofern der Dienst gemäß INSTALLATION.md eingerichtet ist:

   ```bash
   sudo systemctl restart netlab-scan-worker.service
   ```

   Falls PHP-OPcache alte Dateien cached, auch den auf dem Server verwendeten PHP-FPM-Dienst neu starten.
5. Seite neu laden und Gerät erneut scannen. Die bisherige zusätzliche Datenbankspalte `gns3_serial_number` kann bei aktualisierten Bestandsdatenbanken noch physisch vorhanden sein. Sie wird nicht mehr verwendet oder angezeigt. Sie wird bewusst nicht automatisch gelöscht und alte Testwerte werden nicht ungeprüft als physische Identitäten importiert. Bei einer Neuinstallation existiert die Spalte nicht.

## Erwartetes Verhalten

- Eine gültige, eindeutige Seriennummer erscheint im normalen Feld Seriennummer.
- Leere Angaben, Platzhalter und ungültige Seriennummern werden nicht als Identität benutzt. Die Suche läuft über weitere vorhandene Cisco-Ausgabeformate weiter.
- IOSv wird bei eindeutiger Modellangabe als Router erkannt; IOSvL2/VIOS-L2 als Switch. Es gibt keine spezielle Testmodus-Logik.
- Falls zwei aktive Geräte tatsächlich dieselbe Seriennummer liefern, wird der ursprüngliche Identitätskonflikt gemeldet, nun mit der gelesenen Seriennummer in der Meldung. Die zweite Geräteidentität wird nicht überschrieben; die vorhandene Identitätslogik verhindert falsche Zuordnungen.
- Für GNS3-Tests mit identischen virtuellen Seriennummern eine isolierte Testdatenbank pro Gerät verwenden oder die CLI-Ausgaben in den vorhandenen Test-Fixtures mit eindeutigen Testseriennummern simulieren. Dies ändert nicht das Produktivprogramm. Bei Tests mit eindeutigen Seriennummern ist eine gemeinsame Testdatenbank möglich.
- Falls keine gültige Seriennummer erscheint, die Originalantworten `show version`, `show inventory` und (sofern unterstützt) `show license udi` vergleichen. Ohne diese Antworten kann die konkrete Ursache am Gerät nicht abschließend festgestellt werden.

## Verifikation

`python -m unittest discover -s tests -p 'test_*.py'`: 120 Tests erfolgreich, inklusive sieben neuer Parser-/Klassifikationsregressionen. PHP-Syntaxprüfung erfolgreich. PHP-Endpunkt-/Datenbanktests benötigen PDO_SQLite und konnten in der vorliegenden Umgebung nicht ausgeführt werden. Kein Live-Test in GNS3.
