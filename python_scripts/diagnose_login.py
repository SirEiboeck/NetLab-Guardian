"""Manueller, read-only Einzeltest des NetLab-Telnet-Logins.

Es wird keine Datenbank gelesen, kein Passwort in Shell-Argumenten erwartet
und kein Diagnose-/Hardwarebefehl ausgeführt. Nur der EXEC-Prompt wird geprüft.
"""

import argparse
from getpass import getpass
import re

from netmiko.exceptions import NetmikoAuthenticationException, NetmikoTimeoutException
from network_device import NetworkDevice, UnverifiedTelnetSession


def main() -> int:
    parser = argparse.ArgumentParser(description="Cisco-Telnet-Login unabhängig von PHP testen")
    parser.add_argument("host", help="Management-IP des einzelnen Cisco-Geräts")
    parser.add_argument("--username", default="", help="Cisco-Benutzername (auch leer möglich)")
    parser.add_argument("--port", type=int, default=23, help="Telnet-Port, normalerweise 23")
    args = parser.parse_args()
    if args.port < 1 or args.port > 65535:
        parser.error("--port muss zwischen 1 und 65535 liegen")
    password = getpass("Telnet-Passwort (Eingabe bleibt verborgen; leer erlaubt): ")
    print("Verbinde, ohne Enable oder Show-Befehle auszuführen …")
    try:
        with NetworkDevice(
            host=args.host, username=args.username, password=password,
            device_type="cisco_ios_telnet", port=args.port,
        ) as device:
            prompt = device.prompt().strip()
            if not re.fullmatch(r"[^\r\n]{1,120}[>#]", prompt):
                print("Kein bestätigter Cisco-EXEC-Prompt (Anmeldedialog nicht abgeschlossen).")
                return 2
            method = getattr(device.connection, "authentication_method", "unbekannt")
            # Hostname/PROMPT kann nutzerdefiniert sein; keine Roh-Prompts loggen.
            print("Login erfolgreich. EXEC-Modus:", prompt[-1])
            print("Dialogtyp:", method)
            return 0
    except NetmikoAuthenticationException:
        print("Anmeldung nicht bestätigt: Netmiko konnte keinen EXEC-Prompt öffnen.")
    except NetmikoTimeoutException:
        print("Verbindungs-/Anmeldedialog hat die Zeitgrenze überschritten.")
    except UnverifiedTelnetSession:
        print("Telnet antwortet, aber der Cisco-EXEC-Prompt wurde nicht erkannt.")
    except (OSError, EOFError, ValueError):
        print("Der Telnet-Dialog konnte nicht vollständig verarbeitet werden.")
    return 2


if __name__ == "__main__":
    raise SystemExit(main())
