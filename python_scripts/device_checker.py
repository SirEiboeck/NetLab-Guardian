"""Geräte einzeln prüfen, mit nachvollziehbaren Fehlern pro Prüfschritt.

Jeder erfolgreich gelesene Befehl wird weiterhin unverändert dem
DataInterpreter übergeben. Ein Fehler bei einem einzelnen Befehl darf die
Ergebnisse der anderen Befehle nicht verlieren oder alte Incidents schließen.
"""

from concurrent.futures import ThreadPoolExecutor, as_completed
import sys
import traceback

from netmiko.exceptions import (
    NetmikoAuthenticationException,
    NetmikoTimeoutException,
)

from network_device import (
    NetworkDevice, UnverifiedTelnetSession, TelnetConfigurationError, CliModeError,
)
from data_interpreter import DataInterpreter, command_unsupported
from device_metadata import extract_device_metadata


def _issue(command: str, code: str, message: str, details: str) -> dict:
    return {
        "command": command,
        "code": code,
        "message": message,
        "details": " ".join(str(details).split())[:600],
    }


def _diagnostic_error(command: str, code: str, title: str, error: Exception) -> dict:
    # Debugdetails stehen im Serverlog; im Browser reicht ein kurzer Satz.
    first_line = str(error).strip().splitlines()
    return _issue(command, code, title,
                  first_line[0][:180] if first_line else "Der Vorgang konnte nicht abgeschlossen werden.")


def _log_error(host: str, stage: str, error: Exception, credentials: list[dict],
               enable_secrets: list[str] | None = None) -> None:
    """Traceback nur auf stderr; nie auf stdout im JSON-Protokoll.

    Zugangsdaten werden vorsichtshalber maskiert. PHP protokolliert stderr
    ebenfalls nur nach zusätzlicher Maskierung. Kein Passwort ans UI senden.
    """
    details = "".join(traceback.format_exception(type(error), error, error.__traceback__))
    details = f"[NetLab-Check] Gerät {host} / Schritt {stage}\n{details}"
    passwords = sorted(
        ({str(c.get(key, "")) for c in credentials for key in ("password", "enable_secret") if c.get(key)}
         | {secret for secret in (enable_secrets or []) if isinstance(secret, str) and secret}),
        key=len, reverse=True,
    )
    for password in passwords:
        details = details.replace(password, "[Passwort verborgen]")
    print(details[:9000], file=sys.stderr, flush=True)


class DeviceChecker:
    @staticmethod
    def check(device: dict) -> dict:
        host = str(device.get("host", "unbekannt"))
        credentials = device.get("credentials", [])
        enable_pool = device.get("enable_secrets", [])
        # Kein Abbruch der kompletten Credential-Liste bei einem unklaren
        # Telnet-Banner: die übrigen explizit gespeicherten Zugänge probieren.
        had_unverified_dialog = False
        had_rejected_login = False
        for credential in credentials:
            try:
                # Eine Verbindung pro Anmeldeversuch. Auch der in der Rack-JSON
                # eingestellte Port wird nun tatsächlich verwendet.
                with NetworkDevice(
                    host=host,
                    username=credential["username"],
                    password=credential["password"],
                    device_type=device["device_type"],
                    port=device.get("port", 23),
                    enable_secrets=device.get("enable_secrets", []),
                ) as connection:
                    outputs: dict[str, str] = {}
                    command_errors: list[dict] = []
                    # show version ist die kleinste gemeinsame Basis zur
                    # Beurteilung eines betriebsbereiten Cisco-Systems.
                    # Optionale, plattformspezifische Befehle dürfen fehlen.
                    wanted_commands = list(dict.fromkeys(
                        ["show version", *device["commands"]]
                    ))
                    for command in wanted_commands:
                        try:
                            outputs[command] = connection.command(command)
                        except CliModeError as error:
                            command_errors.append(_diagnostic_error(
                                command, "cli_privileges",
                                "Für diesen Befehl fehlen die nötigen Rechte", error,
                            ))
                        except Exception as error:
                            # Nicht als 'evaluated' markieren: Nur ein
                            # erfolgreicher Befehl kann alte Fehler entwarnen.
                            _log_error(host, f"Befehl {command}", error, credentials, enable_pool)
                            command_errors.append(_diagnostic_error(
                                command,
                                "execution_failed",
                                "Der Befehl konnte nicht ausgeführt werden",
                                error,
                            ))

                    # Inventardaten mit derselben Netmiko-Sitzung lesen. Diese
                    # Zusatzabfragen dürfen keine Diagnose-Incidents erzeugen,
                    # falls ein Modell den Befehl nicht unterstützt.
                    metadata_outputs = dict(outputs)
                    for metadata_command in ("show inventory",):
                        if metadata_command not in metadata_outputs:
                            try:
                                metadata_outputs[metadata_command] = connection.command(metadata_command)
                            except Exception:
                                # Optionaler Inventarbefehl, vorhandene Checks bleiben gültig.
                                pass
                    # Inventarauffälligkeiten auch dann diagnostizieren, wenn
                    # `show inventory` nur für die Metadaten benötigt wurde.
                    # Ungültige/nicht unterstützte Antworten sind kein Defekt.
                    if "show inventory" in metadata_outputs:
                        outputs["show inventory"] = metadata_outputs["show inventory"]
                    # show environment / show environment all existieren je
                    # nach IOS-/IOS-XE-/NX-OS-Plattform in anderer Syntax.
                    # Erst die von der Rack-Konfiguration verlangten Befehle
                    # ausführen, danach maximal einen kompatiblen Fallback.
                    if not any(c in outputs for c in ("show environment", "show environment all")):
                        for candidate in ("show environment", "show environment all"):
                            try:
                                environmental_output = connection.command(candidate)
                                if environmental_output.strip() and not command_unsupported(environmental_output):
                                    outputs[candidate] = environmental_output
                                    break
                            except Exception:
                                continue
                    try:
                        prompt = connection.prompt()
                    except Exception:
                        prompt = ""
                    metadata = extract_device_metadata(metadata_outputs, prompt)
                    # Zusatzbefehle nur dann abfragen, wenn die Standardausgabe
                    # kein eindeutiges Chassis-Modell bzw. keine Seriennummer liefert.
                    # Fehlende Berechtigungen dürfen den eigentlichen Check nicht stören.
                    if not metadata.get("serial_number") and "show license udi" not in metadata_outputs:
                        try:
                            metadata_outputs["show license udi"] = connection.command("show license udi")
                            metadata = extract_device_metadata(metadata_outputs, prompt)
                        except Exception:
                            pass
                    if (not metadata.get("model") or not metadata.get("device_type")) and "show platform" not in metadata_outputs:
                        try:
                            metadata_outputs["show platform"] = connection.command("show platform")
                            metadata = extract_device_metadata(metadata_outputs, prompt)
                        except Exception:
                            pass

                    login_method = getattr(connection.connection, "authentication_method", "ssh")
                    # Für das Schul-Labor ist eine funktionierende CLI wichtig,
                    # nicht das Vorhandensein von Passwörtern. `authenticated`
                    # beschreibt weiterhin, ob Credentials überprüft wurden;
                    # `cli_accessible` bedeutet, dass ohne/mit Login Befehle
                    # ausgeführt werden konnten.
                    auth_verified = (login_method not in ("no_login", "username_only")
                                     and credential["password"] != "")

                    try:
                        diagnostics = DataInterpreter(outputs).interpret()
                    except Exception as error:
                        _log_error(host, "DataInterpreter", error, credentials, enable_pool)
                        return {
                            "status": "error",
                            "output": "Die Geräteantwort konnte nicht geprüft werden",
                            "issues": [_diagnostic_error(
                                "_system", "interpreter_error",
                                "Interne Cisco-Auswertung fehlgeschlagen", error,
                            )],
                            "evaluated_commands": [],
                            "metadata": metadata,
                            "authenticated": auth_verified,
                            "cli_accessible": True,
                            "authentication_method": login_method,
                        }

                    if command_errors:
                        # Wenn alle Befehle fehlgeschlagen sind, ersetzt die
                        # konkrete Fehlermeldung die allgemeine 'keine Ausgabe'.
                        diagnostics["issues"] = [
                            issue for issue in diagnostics["issues"]
                            if not (issue["command"] == "_system"
                                    and issue["code"] == "no_diagnostic_output")
                        ] + command_errors
                        diagnostics["status"] = "error"
                        diagnostics["output"] = (
                            f"{len(diagnostics['issues'])} Auffälligkeit(en) oder "
                            "Befehlsfehler erkannt"
                        )
                    # Fehlender Passwortschutz ist kein Fehler in einem
                    # Unterrichtslabor. Hier werden ausschließlich
                    # betriebsrelevante Befunde an PHP zurückgegeben.
                    diagnostics["metadata"] = metadata
                    diagnostics["authenticated"] = auth_verified
                    diagnostics["cli_accessible"] = True
                    diagnostics["authentication_method"] = login_method
                    return diagnostics

            except NetmikoAuthenticationException:
                # Abgewiesene Kombination: mit dem nächsten gespeicherten
                # Zugang in einer neuen Telnet-Sitzung fortfahren.
                had_rejected_login = True
                import time
                time.sleep(0.25)
                continue
            except TelnetConfigurationError:
                return {
                    "status": "error",
                    "output": "Die Telnet-Anmeldung ist unvollständig konfiguriert",
                    "issues": [_issue(
                        "_transport", "telnet_login_unconfigured",
                        "Die VTY-Anmeldung verlangt ein nicht konfiguriertes Passwort",
                        "Auf dem Gerät ist login aktiviert, aber kein VTY-Passwort gesetzt.",
                    )],
                    "evaluated_commands": [],
                    "authenticated": False,
                }
            except UnverifiedTelnetSession:
                # Ein nicht verstandener Prompt beweist noch nicht, dass auch
                # alle anderen bekannten Zugangsdaten fehlschlagen.
                had_unverified_dialog = True
                continue
            except NetmikoTimeoutException:
                return {"status": "unreachable", "authenticated": False}
            except CliModeError as error:
                return {
                    "status": "error",
                    "output": "Der Cisco-Befehlsmodus ist nicht verfügbar",
                    "issues": [_diagnostic_error(
                        "_transport", "cli_mode_invalid",
                        "Die Anmeldung hat keinen nutzbaren Befehlsmodus geöffnet", error,
                    )],
                    "evaluated_commands": [],
                    "authenticated": False,
                }
            except Exception as error:
                _log_error(host, "Verbindungsaufbau oder Verbindungsende", error, credentials, enable_pool)
                return {
                    "status": "error",
                    "output": "Der Gerätezugriff ist fehlgeschlagen",
                    "issues": [_diagnostic_error(
                        "_transport", "connection_error",
                        "Geräteverbindung fehlgeschlagen", error,
                    )],
                    "evaluated_commands": [],
                    "authenticated": False,
                }

        if had_rejected_login:
            return {"status": "authentication_failed", "authenticated": False}
        if had_unverified_dialog:
            return {
                "status": "error",
                "output": "Telnet reagiert, aber der Login-Dialog wurde nicht erkannt",
                "issues": [_issue(
                    "_transport", "unverified_telnet_session",
                    "Unbekannter Telnet-Anmeldedialog",
                    "Ein Login-/EXEC-Prompt wurde nicht erkannt. Weitere gespeicherte Anmeldungen wurden versucht.",
                )],
                "evaluated_commands": [],
                "authenticated": False,
            }
        return {"status": "authentication_failed", "authenticated": False}


class DevicePool:
    def __init__(self, workers: int = 4):
        self.workers = max(1, min(int(workers), 6))

    def run(self, devices: dict) -> dict:
        results = {}
        with ThreadPoolExecutor(max_workers=self.workers) as pool:
            futures = {
                pool.submit(DeviceChecker.check, device): (host, device)
                for host, device in devices.items()
            }
            for future in as_completed(futures):
                host, device = futures[future]
                try:
                    results[host] = future.result()
                except Exception as error:
                    # Unerwartete Fehler künftig immer im gleichen strukturierten
                    # Format ausgeben, statt PHP zu einer Legacy-Meldung zu zwingen.
                    _log_error(host, "DevicePool", error, device.get("credentials", []), device.get("enable_secrets", []))
                    results[host] = {
                        "status": "error",
                        "output": "Die Geräteprüfung hat nicht funktioniert",
                        "issues": [_diagnostic_error(
                            "_transport", "python_exception",
                            "Python-Geräteprüfung fehlgeschlagen", error,
                        )],
                        "evaluated_commands": [],
                        "authenticated": False,
                    }
        return results
