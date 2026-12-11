"""Cisco-CLI via Netmiko, ohne eigenen Telnet-Login- oder Enable-Parser.

Netmiko übernimmt Login-Prompts, Paging, Cisco-Prompt-Erkennung und `enable`.
Eine eigene Steuerung ist nur nötig, um gespeicherte Enable-Secrets einzeln in
frischen Sitzungen zu testen und einen offenen Password:-Dialog nie mit einem
CLI-Befehl zu verwechseln.
"""

import re
import sys
import traceback
import time

from netmiko import ConnectHandler
from netmiko.cisco.cisco_ios import CiscoIosTelnet
from netmiko.exceptions import NetmikoAuthenticationException, NetmikoTimeoutException, ReadTimeout


class UnverifiedTelnetSession(Exception):
    """Kompatibilität mit bestehenden Geräteprüfungen: kein nutzbarer Dialog."""


class CliModeError(Exception):
    """Die Sitzung befindet sich nicht in einem ausführbaren Cisco-Modus."""


class CliCommandTimeout(CliModeError):
    """Ein Befehl erreichte nicht innerhalb des Zeitlimits den Cisco-Prompt."""


class CliSessionUnusable(CliCommandTimeout):
    """Ein Folge-Befehl wurde zum Schutz vor vermischten Ausgaben nicht gesendet."""


# Alte IOS-Geräte brauchen deutlich länger als Netmikos übliche Standardzeit.
# Die gefilterte Plattformabfrage hat eine eigene Grenze, damit der Scan bei
# Images mit minutenlangem Registerdump nicht hängen bleibt.
NORMAL_COMMAND_TIMEOUT = 75
PLATFORM_COMMAND_TIMEOUT = 60
MAX_TIMEOUT_RECONNECTS = 1


# Bei einigen alten Cisco-Images liefert das ungekürzte `show platform`
# Register-/Speicherdumps in riesigem Umfang. Nur relevante Metadatenzeilen
# vom IOS selbst filtern lassen. Keine selbstkonstruierte Pipe aus Benutzereingaben.
PLATFORM_SUMMARY_COMMAND = "show platform | include (Model|Chassis|PID|Serial)"


def cisco_prompt_mode(prompt: str) -> str:
    """Nur bestätigte Cisco-Prompts klassifizieren; ein beliebiges `#` reicht nicht.

    Ein Konfigurationsprompt endet ebenfalls auf #, darf aber nicht mit
    Privileged-EXEC verwechselt werden (show-Kommandos wären dort falsch).
    """
    prompt = prompt.strip()
    if re.fullmatch(r"[^\s\r\n()<>#]{1,120}\(config(?:[-\w]*)?\)#", prompt, re.I):
        return "config"
    if re.fullmatch(r"[^\s\r\n()<>#]{1,120}#", prompt):
        return "privileged"
    if re.fullmatch(r"[^\s\r\n()<>#]{1,120}>", prompt):
        return "user"
    return "unknown"


def bounded_read_command(command: str) -> str:
    """Potenziell riesige Diagnoseausgabe durch IOS-seitige Filter begrenzen."""
    if " ".join(command.strip().lower().split()) == "show platform":
        return PLATFORM_SUMMARY_COMMAND
    return command


class TelnetConfigurationError(UnverifiedTelnetSession):
    """VTY-Login ist aktiviert, aber ein Passwort fehlt."""


class TelnetVtyBusy(UnverifiedTelnetSession):
    """Das Gerät hat ausdrücklich seine VTY-/Sitzungskapazität gemeldet."""


class AuditedCiscoIosTelnet(CiscoIosTelnet):
    """Originaler Netmiko-Cisco-Telnet-Treiber mit minimaler Login-Klassifizierung.

    Wir implementieren *keinen* eigenen Anmeldedialog: `super()` liest
    Username/Password und erkennt Cisco-Prompts. Insbesondere begrenzen wir
    NICHT mehr einzelne write_channel()-Aufrufe, weil Netmiko auf alten IOS
    legitime Prompt-Wiederholungen durchführen kann. Die Rückgabe liefert nur
    Informationen darüber, ob das Gerät überhaupt ein Passwort angefordert hat.
    """

    def verified_exec_prompt(self) -> str:
        """Offene EXEC-Sitzung erkennen, auch bei Telnet-Einstieg in config-if.

        Nur ein eindeutig erkannter Cisco-Konfigurationsmodus wird mit `end`
        verlassen. In Login-/Passwortdialoge oder unbekannte Modi wird nichts
        geschrieben; es werden keine Konfigurationen verändert.
        """
        # Asynchrone IOS-Syslog-Zeilen können direkt nach dem Login die
        # erste Prompt-Abfrage überlagern. Nie einen Login-Dialog als EXEC nehmen.
        for attempt in range(3):
            try:
                prompt = self.find_prompt().strip()
            except (ValueError, ReadTimeout, NetmikoTimeoutException):
                prompt = ""
            if cisco_prompt_mode(prompt) != "unknown":
                break
            if re.search(r"(?i)(?:username|user name|login|password|passcode)\s*:", prompt):
                break
            if attempt < 2:
                time.sleep(0.3)
        if cisco_prompt_mode(prompt) == "config":
            try:
                self.send_command_timing(
                    "end", read_timeout=8, last_read=0.6,
                    cmd_verify=False, strip_prompt=False,
                )
                prompt = self.find_prompt().strip()
            except (ReadTimeout, NetmikoTimeoutException, ValueError) as error:
                raise UnverifiedTelnetSession(
                    "Konfigurationsmodus konnte nicht sicher verlassen werden"
                ) from error
        if cisco_prompt_mode(prompt) not in ("privileged", "user"):
            raise UnverifiedTelnetSession(
                "Kein bestätigter Cisco-EXEC-Prompt nach Anmeldung"
            )
        # Dieser Prompt stammt aus einer aktiv bestätigten Cisco-EXEC-Sitzung.
        # Für spätere Metadaten auch dann aufheben, wenn ein weiterer
        # find_prompt()-Aufruf nach einem optionalen Timeout scheitert.
        self.verified_login_prompt = prompt
        return prompt

    def session_preparation(self):
        """Bereits offenen >/#/config-Prompt ohne Command-Echo-Zwang prüfen."""
        prompt = self.verified_exec_prompt()
        # Erst NACH dem ggf. nötigen `end` den tatsächlichen Base-Prompt
        # speichern: `Router(config)#` darf nicht als Hostname gelten.
        self.base_prompt = prompt[:-1][:80]
        try:
            self.send_command_timing(
                "terminal length 0", read_timeout=5, last_read=0.6,
                cmd_verify=False, strip_prompt=False,
            )
        except ReadTimeout:
            # Paging ist optional; die Show-Kommandos prüfen eigene Timeouts.
            pass

    def read_channel(self):
        """Den vor dem Netmiko-Login gelesenen Banner genau einmal zurückgeben.

        Ohne Puffer würde ein Probe-Read Username:/Password: konsumieren und
        Netmiko könnte anschließend weder den Login-Dialog noch den Prompt sehen.
        """
        pending = getattr(self, "_pending_telnet_output", "")
        if pending:
            self._pending_telnet_output = ""
            output = pending
        else:
            output = super().read_channel()
        if getattr(self, "_observing_telnet_login", False):
            # Nur die Prompt-Art merken, niemals Login-Transkripte persistieren.
            if re.search(r"(?im)^\s*(?:username|user name|user|login|password|passcode)\s*:", output):
                self._telnet_challenge_seen = True
        return output

    def telnet_login(self, *args, **kwargs):
        # Manche alte IOS-/VTY-Images zeigen wie PuTTY nach Telnet-Connect
        # NICHTS bis zum ersten Return. Bei einem tatsächlich stillen Kanal
        # genau ein CR senden, bevor Netmiko seinen normalen Login durchläuft.
        # Ein vorhandener Username:/Password:-Dialog wird dagegen NICHT mit
        # einem leeren Return beantwortet (sonst unnötiger Login-Fehlversuch).
        try:
            initial = super().read_channel()
            if not initial.strip():
                time.sleep(0.5)  # verzögerte Login-Prompts nicht übergehen
                initial += super().read_channel()
        except EOFError as error:
            raise NetmikoAuthenticationException(
                "Telnet-Verbindung während des Login-Dialogs geschlossen"
            ) from error
        if re.search(
            r"(?i)\b(?:all (?:vty )?lines (?:are )?busy|too many (?:users|sessions|connections)|"
            r"maximum (?:number of )?(?:telnet )?(?:sessions|connections) (?:reached|exceeded))\b",
            initial,
        ):
            remote = getattr(self, "remote_conn", None)
            if remote is not None:
                try:
                    remote.close()
                except Exception:
                    pass
            raise TelnetVtyBusy("Cisco meldet ausdrücklich belegte VTY-/Telnet-Sitzungen")
        self._pending_telnet_output = initial
        if (not initial.strip() or re.search(
            r"(?i)press\s+(?:return|enter)\s+to\s+(?:get\s+started|continue)",
            initial,
        )):
            self.write_channel(self.TELNET_RETURN)

        # Netmikos Telnet-Anmeldung muss unterschiedliche Cisco-Promptfolgen
        # selbst abarbeiten dürfen. Der frühere write_channel()-Hook hat bereits
        # einen zweiten Username-/Password-Write als falsches Passwort bewertet.
        # Gerade bei älteren VTY-Images kann so ein Write jedoch Teil des
        # regulären Dialogs sein. Keine automatischen Zugangsdaten-Ersetzungen.
        # Netmikos Standard erkennt auch beliebige Banner-Zeilen, die mit
        # # oder > enden. Nur einen vollständigen Cisco-Prompt akzeptieren.
        if not args:
            kwargs.setdefault("pri_prompt_terminator", r"(?m)^[^\s\r\n()<>#]{1,120}(?:\(config[-\w]*\))?#[ \t\r]*$")
            kwargs.setdefault("alt_prompt_terminator", r"(?m)^[^\s\r\n()<>#]{1,120}>[ \t\r]*$")
            kwargs.setdefault("username_pattern", r"(?m)^[ \t]*(?:username|user name|user|login)[ \t]*:[ \t\r]*$")
            kwargs.setdefault("pwd_pattern", r"(?m)^[ \t]*(?:password|passcode)[ \t]*:[ \t\r]*$")
        self._telnet_challenge_seen = bool(re.search(
            r"(?im)^\s*(?:username|user name|user|login|password|passcode)\s*:", initial
        ))
        self._observing_telnet_login = True
        try:
            transcript = super().telnet_login(*args, **kwargs)
        except NetmikoAuthenticationException as exc:
            # Unvollständig abgebrochene Telnet-Dialoge sauber schließen.
            # Die Original-Exception bleibt erhalten; ein nicht erkannter
            # Cisco-Prompt ist nicht automatisch ein falsches Passwort.
            remote = getattr(self, "remote_conn", None)
            if remote is not None:
                try:
                    remote.close()
                except Exception:
                    pass
            if "password required, but none set" in str(exc).lower():
                raise TelnetConfigurationError(
                    "VTY-Login ist aktiv, aber kein VTY-Passwort konfiguriert"
                ) from None
            if not self._telnet_challenge_seen:
                raise UnverifiedTelnetSession(
                    "Telnet-Dialog ohne erkannten Login- oder EXEC-Prompt beendet"
                ) from None
            raise
        finally:
            self._observing_telnet_login = False

        # Nicht zur Geräteantwort/PHP schicken: Das Dialog-Transkript kann
        # Login-Banner oder geheime Inhalte enthalten. Nur den Typ speichern.
        # Auf Telnet kann die Eingabe direkt neben dem Prompt stehen
        # ("Username: admin" / "Password: ********"). Nur auf Zeilenende
        # zu prüfen verliert dann trotz erfolgreichem Login die Zuordnung.
        dialog = (initial + "\n" + transcript).replace("\r", "\n")
        user_prompt = bool(re.search(
            r"(?im)^\s*(?:username|user name|user|login)\s*:", dialog
        ))
        password_prompt = bool(re.search(
            r"(?im)^\s*(?:password|passcode)\s*:", dialog
        ))
        if password_prompt:
            self.authentication_method = "username_password" if user_prompt else "vty_password_only"
        elif user_prompt:
            self.authentication_method = "username_only"
        else:
            self.authentication_method = "no_login"
        return transcript


def _issue(command: str, code: str, message: str, details: str) -> dict:
    return {
        "command": command,
        "code": code,
        "message": message,
        "details": " ".join(str(details).split())[:600],
    }


def _diagnostic_error(command, code, title, error):
    return _issue(command, code, title, type(error).__name__)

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


class NetworkDevice:
    def __init__(self, host, username, password, device_type="cisco_ios_telnet", port=23,
                 enable_secret="", enable_secrets=None):
        self.connection = None
        self._enable_attempted = False
        self._enable_succeeded = False
        self._cli_desynced = False
        self._timeout_reconnects = 0
        self.used_enable_secret_index = None
        self._device_type = device_type
        self._params = dict(
            host=host, username=username, password=password, secret=enable_secret,
            port=port, conn_timeout=12, auth_timeout=20, banner_timeout=20,
            fast_cli=False, global_cmd_verify=False,
        )
        # Ein eigener Enable-Secret hat Vorrang; danach folgen alle gespeicherten
        # Kandidaten (auch das leere Secret). Begrenzung schützt vor Lockouts.
        candidates = ([enable_secret] if enable_secret != "" else []) + list(enable_secrets or [])
        self.enable_secrets = list(dict.fromkeys(s for s in candidates if isinstance(s, str)))[:24]
        try:
            # Die Diagnose beginnt erst nach expliziter Prüfung des # Prompts.
            # show-Befehle im User-EXEC (>) gelten nicht als vollständiger Scan.
            self._open()
        except BaseException:
            self.close()
            raise

    @staticmethod
    def _logout_open_telnet_session(connection):
        """Eine offene EXEC-Sitzung genau einmal verlassen, danach Socket schließen.

        `end` ist für config# zuständig (im Cisco-Treiber bereits erledigt);
        `exit` im EXEC-Modus beendet dagegen das Telnet-Login. Hier bewusst
        NICHT noch `disconnect()` aufrufen: Netmikos Cleanup könnte ein
        zweites `exit` in einen gerade erschienenen Login-Dialog senden.
        """
        try:
            prompt = connection.verified_exec_prompt()
            if cisco_prompt_mode(prompt) not in ("privileged", "user"):
                raise UnverifiedTelnetSession(
                    "Kein bestätigter EXEC-Modus für kontrollierten Telnet-Logout"
                )
            connection.write_channel("exit" + connection.RETURN)
        except (OSError, EOFError):
            # Die Gegenseite darf die Sitzung beim Logout bereits schließen.
            pass
        finally:
            remote = getattr(connection, "remote_conn", None)
            if remote is not None:
                try:
                    remote.close()
                except (OSError, EOFError):
                    pass

    def _open(self):
        if self._device_type == "cisco_ios_telnet":
            # Einen bereits erreichbaren EXEC-Prompt DIREKT übernehmen.
            # Ein automatisch erzwungener Logout + Reconnect verdoppelt die
            # Telnet-Verbindungsanzahl und kann bei knapp bemessenen VTY-Lines
            # (oder parallel geöffnetem PuTTY) gerade funktionierende Geräte
            # aussperren. Bei no_login wurden keine Credentials herausgefordert:
            # authentication_method bleibt no_login und es wird KEINE
            # Credential-ID als bestätigt markiert.
            self.connection = AuditedCiscoIosTelnet(
                device_type=self._device_type, **self._params,
            )
        elif self._device_type.endswith("_telnet"):
            # Bei anderen Plattformen gibt es keinen passenden Cisco-Treiber.
            raise UnverifiedTelnetSession("Telnet-Gerätetyp wird nicht unterstützt")
        else:
            self.connection = ConnectHandler(device_type=self._device_type, **self._params)

    def _reconnect(self):
        # Nach einem abgewiesenen Enable-Passwort kann IOS noch bei `Password:`
        # stehen. Eine neue Sitzung ist sicherer als unbekannte Prompts zu parsen
        # oder ein weiteres Secret in den alten Dialog zu schicken.
        self.close()
        self._cli_desynced = False
        # Neu verbundene Sitzungen beginnen erneut in >. Nie den alten
        # erfolgreich geprüften #-Modus oder das Enable-Secret übernehmen.
        self._enable_attempted = False
        self._enable_succeeded = False
        self.used_enable_secret_index = None
        try:
            self._open()
        except (NetmikoAuthenticationException, NetmikoTimeoutException) as error:
            raise CliModeError(
                "Nach abgelehntem Enable-Secret konnte die CLI nicht erneut geöffnet werden"
            ) from error

    def __enter__(self):
        return self

    def __exit__(self, exc_type, exc_value, traceback):
        self.close()

    @staticmethod
    def _permission_error(output):
        return bool(re.search(
            r"(?im)^\s*%?\s*(?:authorization failed|permission denied|"
            r"access denied|not authorized|insufficient privileges|"
            r"privilege level too low|command authorization failed)\b",
            output,
        ))

    def ensure_exec_mode(self):
        """Cisco-Privileged-EXEC (#) vor *jeder* Diagnose bestätigen.

        Ein passwortloses `enable` wird zuerst getestet (Schullabor). Die
        gespeicherten Secrets werden nur nacheinander in frischen Sessions
        versucht. CLI-Befehle werden nie in einen offenen Password:-Dialog
        geschrieben.
        """
        conn = self.connection
        if self._cli_desynced:
            # Nie erneut in den möglicherweise noch laufenden Output schreiben.
            # Eine EINMALIGE neue Sitzung erlaubt die übrigen Checks; der
            # fehlgeschlagene Befehl selbst wird nicht wiederholt.
            if getattr(self, "_timeout_reconnects", 0) >= MAX_TIMEOUT_RECONNECTS:
                raise CliSessionUnusable(
                    "Nach erneutem CLI-Timeout keine weitere Sitzung geöffnet"
                )
            self._timeout_reconnects = getattr(self, "_timeout_reconnects", 0) + 1
            try:
                self._reconnect()
            except Exception as exc:
                self._cli_desynced = True
                raise CliSessionUnusable(
                    "Neue CLI-Sitzung nach Timeout nicht erreichbar"
                ) from exc
            conn = self.connection
        if conn is None:
            raise CliModeError("Keine Cisco-EXEC-Sitzung verfügbar")
        if self._enable_succeeded:
            return
        try:
            # Netmikos check_enable_mode() sucht nur nach #. Das trifft
            # auch auf Router(config)# zu! Bei Telnet deshalb den echten
            # Prompt verifizieren, bei Bedarf config mit `end` verlassen.
            if isinstance(conn, AuditedCiscoIosTelnet):
                prompt = conn.verified_exec_prompt()
                if cisco_prompt_mode(prompt) == "privileged":
                    self._enable_succeeded = True
                    return
            elif conn.check_enable_mode():
                self._enable_succeeded = True
                return
        except (ValueError, NetmikoTimeoutException, ReadTimeout):
            pass
        if self._enable_attempted:
            raise CliModeError("Privileged-EXEC (#) konnte nicht erreicht werden")
        self._enable_attempted = True

        # Bei bekannten Secrets nicht zuerst ein leeres Passwort versuchen:
        # Das würde auf geschützten Geräten einen unnötigen Fehlversuch zählen.
        # Bei offenem `enable` gelangt Netmiko auch mit konfiguriertem Secret
        # direkt zu #, ohne das Secret zu senden.
        attempts = [
            (secret, index) for index, secret in enumerate(self.enable_secrets)
            if secret != ""
        ] or [("", None)]
        for attempt, (secret, index) in enumerate(attempts):
            if attempt:
                self._reconnect()  # Ein früheres Password: niemals weiterverwenden
            conn = self.connection
            conn.secret = secret
            try:
                enable_answer = conn.enable()
                if conn.check_enable_mode():
                    self._enable_succeeded = True
                    # Nur zuordnen, wenn Netmiko einen tatsächlichen
                    # Passwort-Prompt gesehen hat (bei passwortlosem # wurde
                    # der gespeicherte Wert nie am Gerät getestet).
                    password_required = bool(re.search(
                        r"(?im)\b(?:password|passcode)\s*:",
                        enable_answer if isinstance(enable_answer, str) else "",
                    ))
                    self.used_enable_secret_index = index if password_required else None
                    return
            except (ValueError, NetmikoTimeoutException, NetmikoAuthenticationException, ReadTimeout):
                continue

        # Fehlende Privilegien sind keine kaputte Hardware, aber der Scan
        # ist nicht aussagekräftig. Keine Befehle in `>` absetzen.
        self.close()
        raise CliModeError(
            "Privileged-EXEC (#) nicht erreichbar; Enable-Zugang prüfen"
        )

    def _send(self, cmd, timeout=None):
        """Einmalig senden und auf den Prompt warten, auch bei älteren Images.

        Ein Timeout lässt die alte Sitzung unsynchronisiert. Der nächste
        Befehl darf nur über eine frische Sitzung ausgeführt werden.
        """
        if self._cli_desynced:
            raise CliSessionUnusable("Vorheriger Cisco-Befehl hat die CLI blockiert")
        if timeout is None:
            timeout = (PLATFORM_COMMAND_TIMEOUT if cmd == PLATFORM_SUMMARY_COMMAND
                       else NORMAL_COMMAND_TIMEOUT)
        try:
            # Netmiko sucht bei auto_find_prompt=False standardmäßig nur nach
            # base_prompt (z.B. "Switch"). Das trifft schon auf die Uptime-Zeile
            # zu und kann die Antwort mitten im Text abschneiden.
            conn = self.connection
            prompt = getattr(conn, 'verified_login_prompt', '')
            if not isinstance(prompt, str) or cisco_prompt_mode(prompt) not in ('privileged', 'user'):
                prompt = conn.find_prompt().strip()
                if cisco_prompt_mode(prompt) != 'privileged':
                    raise CliModeError('Kein bestätigter Privileged-EXEC-Prompt')
                conn.verified_login_prompt = prompt
            expect = r'(?m)^' + re.escape(prompt.strip()[:-1]) + r'#[ \t\r\n]*\Z'
            output = conn.send_command(
                cmd, read_timeout=timeout, auto_find_prompt=False, cmd_verify=False,
                expect_string=expect, strip_prompt=False,
            )
            return re.sub(expect, '', output).rstrip() if isinstance(output, str) else output
        except ReadTimeout as exc:
            self._cli_desynced = True
            raise CliCommandTimeout(
                f"Cisco-Prompt nach {timeout} Sekunden nicht erkannt; "
                "alte Sitzung nicht erneut verwendet"
            ) from exc

    def command(self, cmd, timeout=None):
        """Sendet einen lesenden CLI-Befehl; timeout begrenzt das Warten auf den Prompt."""
        self.ensure_exec_mode()
        cmd = bounded_read_command(cmd)
        output = self._send(cmd) if timeout is None else self._send(cmd, timeout)
        if self._permission_error(output):
            raise CliModeError("Cisco hat den Befehl trotz #-Modus abgelehnt")
        return output

    def prompt(self):
        return self.connection.find_prompt()

    def commands(self, cmds):
        return {cmd: self.command(cmd) for cmd in cmds}

    def close(self):
        connection, self.connection = self.connection, None
        if connection is None:
            return
        try:
            if not self._cli_desynced or getattr(connection, "remote_conn", None) is None:
                connection.disconnect()
        except Exception:
            pass
        finally:
            for attribute in ("remote_conn", "remote_conn_pre"):
                remote = getattr(connection, attribute, None)
                if remote is not None:
                    try:
                        remote.close()
                    except Exception:
                        pass

    @staticmethod
    def check(device, inspect):
        """Versucht gespeicherte Credentials; inspect erhält eine bestätigte #-Sitzung."""
        host = str(device.get("host", "unbekannt"))
        credentials = list(device.get("credentials", []))
        if (device.get("device_type", "").endswith("_telnet")
                and not any(c.get("username") == "" and c.get("password") == ""
                            for c in credentials)):
            credentials.append({"id": None, "username": "", "password": ""})
        enable_pool = device.get("enable_secrets", [])
        had_unverified_dialog = False
        had_rejected_login = False
        had_connection_timeout = False
        login_attempts = 0
        had_login_without_enable = False
        authenticated_login_without_enable = False
        for credential in credentials:
            login_attempts += 1
            login_method = None
            try:
                with NetworkDevice(
                    host=host,
                    username=credential["username"],
                    password=credential["password"],
                    device_type=device["device_type"],
                    port=device.get("port", 23),
                    enable_secrets=device.get("enable_secrets", []),
                ) as connection:
                    login_method = getattr(connection.connection, "authentication_method", "ssh")
                    connection.ensure_exec_mode()
                    initial_enable_index = getattr(connection, "used_enable_secret_index", None)
                    result = inspect(connection, device)
                    login_method = getattr(connection.connection, "authentication_method", login_method)
                    verified = login_method not in ("no_login", "username_only") and bool(credential.get("password"))
                    result.update(authenticated=verified, cli_accessible=True,
                                  login_succeeded=True, authentication_method=login_method,
                                  login_attempts=login_attempts)
                    index = getattr(connection, "used_enable_secret_index", None)
                    if index is None:
                        index = initial_enable_index
                    if type(index) is int and 0 <= index < len(enable_pool):
                        result["enable_secret_index"] = index
                    credential_id = credential.get("id")
                    if verified and type(credential_id) is int and credential_id > 0:
                        result["credential_id"] = credential_id
                    return result

            except NetmikoAuthenticationException:
                had_rejected_login = True
                time.sleep(0.25)
                continue
            except TelnetVtyBusy:
                return {
                    "status": "error",
                    "output": "Alle verfügbaren Telnet-VTY-Sitzungen sind belegt",
                    "issues": [_issue(
                        "_transport", "telnet_vty_busy",
                        "Cisco meldet belegte Telnet-VTY-Sitzungen",
                        "show users / show line am Gerät prüfen; andere PuTTY-Sitzungen "
                        "werden vom Scanner nicht beendet.",
                    )],
                    "evaluated_commands": [],
                    "authenticated": False,
                }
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
                had_unverified_dialog = True
                continue
            except NetmikoTimeoutException:
                had_connection_timeout = True
                continue
            except CliModeError:
                if login_method is not None:
                    had_login_without_enable = True
                    if (login_method in ("ssh", "username_password", "vty_password_only")
                            and credential.get("password")):
                        authenticated_login_without_enable = True
                else:
                    had_unverified_dialog = True
                continue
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

        if had_login_without_enable:
            return {
                "status": "error",
                "output": "Login erfolgreich; Privileged-EXEC (#) nicht erreichbar",
                "issues": [_issue(
                    "_transport", "enable_secret_rejected",
                    "Login erfolgreich, aber Enable-Zugang nicht möglich",
                    "Mindestens ein Login hat einen Cisco-EXEC-Prompt geöffnet. "
                    "Kein gespeichertes Enable-Secret erreichte den #-Modus.",
                )],
                "evaluated_commands": [],
                "authenticated": authenticated_login_without_enable,
                "login_succeeded": True,
                "cli_accessible": False,
            }
        if had_unverified_dialog or (had_connection_timeout and had_rejected_login):
            return {
                "status": "error",
                "output": "Telnet reagiert, aber der Login-Dialog wurde nicht erkannt",
                "issues": [_issue(
                    "_transport", "unverified_telnet_session",
                    "Unbekannter Telnet-Anmeldedialog",
                    "Ein Login-/EXEC-Prompt wurde nicht erkannt. Weitere gespeicherte Anmeldungen wurden versucht. "
                    "Eine bereits bestehende aktive Telnet Verbindung kann das Login verhindern. ",
                )],
                "evaluated_commands": [],
                "authenticated": False,
                "login_attempts": login_attempts,
            }
        if had_rejected_login:
            return {"status": "authentication_failed", "authenticated": False,
                    "login_attempts": login_attempts}
        if had_connection_timeout:
            return {
                "status": "error",
                "output": "Telnet-/SSH-Dialog nicht erreichbar",
                "issues": [_issue(
                    "_transport", "telnet_no_response",
                    "Kein bestätigter Geräte-Prompt (möglicherweise VTY belegt)",
                    "Der Verbindungsaufbau bzw. Anmelde-Banner lief ins Zeitlimit. "
                    "Das beweist weder falsche Credentials noch eine belegte VTY-Line. ",
                )],
                "evaluated_commands": [],
                "authenticated": False,
                "login_attempts": login_attempts,
            }
        return {"status": "authentication_failed", "authenticated": False,
                "login_attempts": login_attempts}
