"""Cisco-CLI via Netmiko, ohne eigenen Telnet-Login- oder Enable-Parser.

Netmiko übernimmt Login-Prompts, Paging, Cisco-Prompt-Erkennung und `enable`.
Eine eigene Steuerung ist nur nötig, um gespeicherte Enable-Secrets einzeln in
frischen Sitzungen zu testen und einen offenen Password:-Dialog nie mit einem
CLI-Befehl zu verwechseln.
"""

import re

from netmiko import ConnectHandler
from netmiko.cisco.cisco_ios import CiscoIosTelnet
from netmiko.exceptions import NetmikoAuthenticationException, NetmikoTimeoutException, ReadTimeout


class UnverifiedTelnetSession(Exception):
    """Kompatibilität mit bestehenden Geräteprüfungen: kein nutzbarer Dialog."""


class CliModeError(Exception):
    """Die Sitzung befindet sich nicht in einem ausführbaren Cisco-Modus."""


class TelnetConfigurationError(UnverifiedTelnetSession):
    """VTY-Login ist aktiviert, aber ein Passwort fehlt."""


class AuditedCiscoIosTelnet(CiscoIosTelnet):
    """Originaler Netmiko-Cisco-Telnet-Treiber mit minimaler Login-Klassifizierung.

    Wir implementieren *keinen* eigenen Anmeldedialog mehr: `super()` liest
    Username/Password und erkennt die Cisco-Prompts. Die Rückgabe liefert nur
    Informationen darüber, ob das Gerät überhaupt ein Passwort angefordert hat.
    """

    def write_channel(self, out_data):
        # Netmiko kann nach einer Ablehnung denselben Benutzernamen bzw. dasselbe
        # Passwort erneut schreiben. Ein gespeichertes Paar darf pro Verbindung
        # nur einmal geprüft werden (cisco:cisco benötigt zwei gleiche Writes).
        if getattr(self, "_login_in_progress", False) and out_data.endswith("\r"):
            value = out_data[:-1]
            if value and value in (self.username, self.password):
                sent = self._login_values_sent.get(value, 0)
                limit = 2 if self.username == self.password == value else 1
                if sent >= limit:
                    raise NetmikoAuthenticationException(
                        "Gespeicherte Telnet-Kombination abgelehnt; nächster Zugang"
                    )
                self._login_values_sent[value] = sent + 1
        return super().write_channel(out_data)

    def telnet_login(self, *args, **kwargs):
        self._login_in_progress = True
        self._login_values_sent = {}
        try:
            # Netmiko selbst verarbeitet und wartet auf die Login-Prompts.
            # Wiederholtes Senden desselben nicht-leeren Passworts verhindert
            # ausschließlich write_channel(), ohne eigene Prompt-Heuristiken.
            transcript = super().telnet_login(*args, **kwargs)
        except NetmikoAuthenticationException as exc:
            # Bei einem durch uns begrenzten Retry muss der Telnet-Socket
            # ausdrücklich geschlossen werden (Netmiko erreicht sonst seine
            # eigene Cleanup-Stelle nicht mehr).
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
            raise
        finally:
            self._login_in_progress = False

        # Nicht zur Geräteantwort/PHP schicken: Das Dialog-Transkript kann
        # Login-Banner oder geheime Inhalte enthalten. Nur den Typ speichern.
        lines = [line.strip().casefold() for line in transcript.replace("\r", "\n").splitlines()]
        user_prompt = any(line.endswith(("username:", "user name:", "login:")) for line in lines)
        password_prompt = any(line.endswith(("password:", "passcode:")) for line in lines)
        if password_prompt:
            self.authentication_method = "username_password" if user_prompt else "vty_password_only"
        elif user_prompt:
            self.authentication_method = "username_only"
        else:
            self.authentication_method = "no_login"
        return transcript


class NetworkDevice:
    def __init__(self, host, username, password, device_type="cisco_ios_telnet", port=23,
                 enable_secret="", enable_secrets=None):
        self.connection = None
        self._enable_attempted = False
        self._enable_succeeded = False
        self._device_type = device_type
        self._params = dict(
            host=host, username=username, password=password, secret=enable_secret,
            port=port, conn_timeout=5, auth_timeout=8, banner_timeout=8,
            read_timeout_override=15, fast_cli=False,
        )
        # Ein eigener Enable-Secret hat Vorrang; danach folgen alle gespeicherten
        # Kandidaten (auch das leere Secret). Begrenzung schützt vor Lockouts.
        candidates = ([enable_secret] if enable_secret != "" else []) + list(enable_secrets or [])
        self.enable_secrets = list(dict.fromkeys(s for s in candidates if isinstance(s, str)))[:24]
        try:
            # Nicht vorbeugend `enable` starten: viele show-Befehle funktionieren
            # bereits im User-EXEC, ein fehlgeschlagenes Enable ist dann egal.
            self._open()
        except BaseException:
            self.close()
            raise

    def _open(self):
        if self._device_type == "cisco_ios_telnet":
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
    def _needs_privileged_exec(cmd):
        """Wenige bekannte privilegierte Lese-Befehle *vor* Ausführung erkennen.

        Sonstige Befehle bleiben erst einmal im vorhandenen EXEC-Modus. Gibt
        IOS später eine echte Berechtigungsverweigerung aus, wird `enable`
        gezielt nachgeholt.
        """
        normalized = " ".join(cmd.strip().lower().split())
        return normalized.startswith((
            "show running-config", "show run", "show startup-config",
            "more system:running-config", "show archive config",
        ))

    @staticmethod
    def _permission_error(output):
        return bool(re.search(
            r"(?im)^\s*%?\s*(?:authorization failed|permission denied|"
            r"access denied|not authorized|insufficient privileges|"
            r"privilege level too low|command authorization failed)\b",
            output,
        ))

    def ensure_exec_mode(self):
        """Privilegien nur bei tatsächlich benötigten Befehlen anfordern."""
        conn = self.connection
        if conn is None:
            raise CliModeError("Keine Cisco-Verbindung geöffnet")
        if self._enable_succeeded:
            return
        try:
            if conn.check_enable_mode():
                self._enable_succeeded = True
                return
        except (ValueError, NetmikoTimeoutException):
            # Bei dynamischen Prompts kann die Modusprüfung selbst fehlschlagen.
            # Nicht als erfolgreiche Privilegienprüfung interpretieren.
            pass
        if self._enable_attempted:
            raise CliModeError("Keines der gespeicherten Enable-Secrets wurde akzeptiert")
        self._enable_attempted = True
        if not self.enable_secrets:
            raise CliModeError("Für diesen Befehl wird ein Enable-Secret benötigt, aber keines ist vorhanden")

        for index, secret in enumerate(self.enable_secrets):
            if index:
                self._reconnect()
            conn = self.connection
            conn.secret = secret
            try:
                conn.enable()
                if conn.check_enable_mode():
                    self._enable_succeeded = True
                    return
            except (ValueError, NetmikoTimeoutException, NetmikoAuthenticationException):
                # IOS kann nach drei Fehlversuchen wieder `>` anzeigen; der
                # nächste Versuch startet immer in einer neuen Sitzung.
                continue

        # Alten Password:-Dialog niemals für CLI-Befehle wiederverwenden.
        self._reconnect()
        if self.connection.check_enable_mode():
            self._enable_succeeded = True
            return
        raise CliModeError("Alle gespeicherten Enable-Secrets wurden abgelehnt")

    def _send(self, cmd):
        try:
            # Kein auf dem Anfang der Sitzung gecachter Hostname als Regex.
            # Auf manchen IOS-Varianten ändert sich das Prompt zwischen Checks.
            return self.connection.send_command(
                cmd, read_timeout=15, auto_find_prompt=False,
            )
        except ReadTimeout:
            # Reine Leseabfragen: Ausweichweg ohne starre Prompt-Regex. Für
            # unbekannte/ändernde Befehle KEINE blinde Wiederholung.
            if not cmd.strip().lower().startswith(("show ", "dir ")):
                raise
            result = self.connection.send_command_timing(
                cmd, read_timeout=15, last_read=2,
            )
            if not result.strip():
                raise CliModeError("Cisco lieferte keine verwertbare Antwort auf den Lese-Befehl")
            return result

    def command(self, cmd):
        if self._needs_privileged_exec(cmd):
            self.ensure_exec_mode()
        output = self._send(cmd)
        if self._permission_error(output):
            if not self._enable_attempted:
                self.ensure_exec_mode()
                output = self._send(cmd)
            if self._permission_error(output):
                raise CliModeError("Cisco hat diesen Befehl mangels Privilegien abgelehnt")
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
            connection.disconnect()
        except Exception:
            pass
        finally:
            remote = getattr(connection, "remote_conn", None)
            if remote is not None:
                try:
                    remote.close()
                except Exception:
                    pass
