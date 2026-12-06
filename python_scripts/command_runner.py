"""Decorator und Ausführung der lesenden CLI-Prüfungen."""
import re
from dataclasses import dataclass
from network_device import (CliCommandTimeout, CliSessionUnusable, CliModeError,
                            bounded_read_command)
# CLI-Fehlerbehandlung gilt für alle registrierten Befehle.
_UNSUPPORTED = re.compile(
    r"(?im)^\s*(?:(?:%|Error\s*:)\s*)?(?:invalid input detected|incomplete command|"
    r"ambiguous command|unknown command|unrecognized command|"
    r"unsupported command|command not supported|this command is not supported|"
    r"not supported on this platform|command not found|syntax error|invalid command|"
    r"unrecognised command|unrecognized input|unknown input|bad command)\b"
)
_ACCESS_DENIED = re.compile(
    r"(?im)^\s*(?:%\s*)?(?:authorization failed|permission denied|"
    r"access denied|not authorized|insufficient privileges|privilege level too low)\b"
)
_COMMAND_ERROR = re.compile(
    r"(?im)^\s*(?:%\s*)?(?:error\s*[:\-]|error\s+executing\b|"
    r"command\s+execution\s+failed\b|failed\s+to\s+execute\b|"
    r"unable\s+to\s+execute\b)"
)

def command_unsupported(output: str) -> bool:
    """Ob diese CLI-Antwort den Befehl explizit als unbekannt meldet."""
    return bool(_UNSUPPORTED.search(output))

SUCCESS = 'success'
NOT_FOUND = 'not_parsable'
FAILED = 'failed'
NEXT_FALLBACK = 'next_fallback'


@dataclass(frozen=True)
class Command:
    fallback_id: int
    command: str
    regex: re.Pattern | None
    timeout: float
    use_fallback: bool
    throw_error: bool
    info: str


def fallback_command(fallback_id, command, regex=None, timeout=75, use_fallback=True,
                     throw_error=False, info=''):
    """Deklariert eine Variante einer Prüfung.

    fallback_id: Ausführungsreihenfolge (kleinste zuerst), pro Funktion eindeutig.
    command: Ein lesender Cisco-show-Befehl.
    regex: Optionaler Regex (MULTILINE); Gruppe 1 oder gesamter Treffer.
           Ohne Regex wird die vollständige Ausgabe übergeben.
    timeout: Sekunden bis zum CLI-Prompt, ohne Login/Reconnect.
    use_fallback: Bei einem Fehlschlag die nächste Variante versuchen.
    throw_error: Bei endgültigem Fehlschlag einen Website-Incident erzeugen.
    info: Optionaler kurzer Hinweis zur Plattform im Befehlsprotokoll.

    Die Funktion erhält (fallback_id, command_output) und liefert (Wert, Meldung, Status).
    Bei leerer Ausgabe oder fehlendem Regex-Treffer ist command_output None.
    NEXT_FALLBACK fordert die nächste Variante an (nur bei use_fallback=True).
    Ungültige Befehle und Transportfehler werden vor der Funktion behandelt.
    """
    if type(fallback_id) is not int or fallback_id < 0 or not 1 <= timeout <= 300:
        raise ValueError('Ungültige ID oder Timeout (1–300 Sekunden)')
    if (not re.fullmatch(r'show\s+[^\x00-\x1f\x7f;]+', command, re.I) or
            re.search(r'\|\s*(?:redirect|append|tee|save|file|shell)\b', command, re.I)):
        raise ValueError('Nur einzelne lesende show-Befehle sind erlaubt')
    spec = Command(fallback_id, command, re.compile(regex, re.M) if regex is not None else None,
                   timeout, use_fallback, throw_error, info)

    def decorate(function):
        variants = getattr(function, 'variants', [])
        if any(item.fallback_id == fallback_id for item in variants):
            raise ValueError(f'{function.__name__}: doppelte Fallback-ID {fallback_id}')
        function.variants = sorted([*variants, spec], key=lambda item: item.fallback_id)
        return function
    return decorate


class CommandRunner:
    def __init__(self, device):
        self.device = device
        self.outputs = {}
        self.reads = {}
        self.log = []
        self.issues = []
        self.evaluated = []
        self.skipped = []
        self.completed = []
        self.handled = set()

    def read(self, spec):
        """Ein CLI-Befehl wird pro Scan höchstens einmal übertragen."""
        command = bounded_read_command(spec.command)
        if command in self.reads:
            return self.reads[command]
        try:
            output = self.device.command(spec.command, timeout=spec.timeout)
            if isinstance(output, str):
                output = re.sub(r'\r+\n|\n\r|\r', '\n', output)
                output = re.sub(r'\x1b\[[0-?]*[ -/]*[@-~]', '', output).replace('\x00', '').strip()
            if not isinstance(output, str):
                result = (None, 'not_parsable', 'Ungültiges Antwortformat')
            elif command_unsupported(output):
                result = (None, 'unrecognised', 'Befehl wird auf diesem Gerät nicht unterstützt')
            elif _ACCESS_DENIED.search(output):
                result = (None, 'access_denied', 'CLI-Berechtigung fehlt')
            elif command != 'show logging profile hardware-diagnostics' and _COMMAND_ERROR.search(output):
                result = (None, FAILED, 'CLI meldet einen Ausführungsfehler')
            else:
                if output:
                    self.outputs[spec.command] = output
                result = (output or None, SUCCESS if output else 'no_output', 'Keine Ausgabe vom Gerät')
        except CliSessionUnusable:
            result = (None, 'skipped', 'Nach vorherigem Timeout keine sichere CLI-Sitzung; nicht gesendet')
        except CliCommandTimeout:
            result = (None, FAILED, f'CLI-Zeitlimit überschritten ({spec.timeout:g} Sekunden)')
        except CliModeError:
            result = (None, 'access_denied', 'CLI-Berechtigung oder EXEC-Modus fehlt')
        except Exception as error:
            result = (None, FAILED, f'Befehl fehlgeschlagen ({type(error).__name__})')
        self.reads[command] = result
        return result

    def run(self, function):
        """Führt Varianten nach ID aus; nur ein endgültiger Fehler wird ein Incident."""
        self.handled.update(spec.command for spec in function.variants)
        for spec in function.variants:
            command = bounded_read_command(spec.command)
            raw, status, message = self.read(spec)
            value = None
            if status in (SUCCESS, 'no_output'):
                try:
                    match = spec.regex.search(raw) if raw is not None and spec.regex else None
                    parsed = (match.group(1) if spec.regex.groups else match.group(0)) if match else (
                        raw if spec.regex is None else None)
                    value, message, status = function(spec.fallback_id, parsed)
                    if status not in (SUCCESS, NOT_FOUND, FAILED, NEXT_FALLBACK) or not isinstance(message, str) or not message.strip():
                        raise ValueError('Ungültiger Status oder leere Meldung')
                    if status == NEXT_FALLBACK:
                        # Verworfene Antworten liefern keine Daten oder Befunde.
                        value, status = None, NOT_FOUND
                    if status == SUCCESS and raw is None:
                        status, message = 'no_output', 'Keine Ausgabe vom Gerät'
                    elif status == NOT_FOUND and raw is None:
                        status = 'no_output'
                except Exception as error:
                    value, status, message = None, FAILED, f'Auswertung fehlgeschlagen ({type(error).__name__})'
            # Diagnosebefunde behalten ihre stabilen Incident-IDs.
            if isinstance(value, dict) and 'issues' in value and 'evaluated_commands' in value:
                # Höchstens 150 Befunde pro Regel; bei abgeschnittenen Ergebnissen
                # dürfen frühere Incidents nicht als vollständig geprüft gelten.
                counts = {}
                overflow = False
                for issue in value['issues']:
                    code = issue['code'].split('.', 1)[0]
                    counts[code] = counts.get(code, 0) + 1
                    if counts[code] <= 150:
                        self.issues.append(issue)
                    else:
                        overflow = True
                if overflow:
                    status, message = FAILED, 'Zu viele Befunde; Auswertung unvollständig'
                else:
                    self.evaluated.extend(value['evaluated_commands'])
                    if status == SUCCESS and value['issues']:
                        status = 'findings'
            if status not in (SUCCESS, 'findings'):
                self.skipped.append(command)
            self.log.append({'command': command, 'status': status,
                             'detail': str(message) + (f' ({spec.info})' if spec.info else ''),
                             'optional': not spec.throw_error or status not in (SUCCESS, 'findings')})
            if status in (SUCCESS, 'findings'):
                self.completed.append(bounded_read_command(function.variants[0].command))
                self.completed.append(command)
                return value
            if not spec.use_fallback:
                break
        if spec.throw_error:
            self.log[-1]['optional'] = False
            self.issues.append({'command': bounded_read_command(function.variants[0].command),
                                'code': 'execution_failed',
                                'message': str(message),
                                'details': f'{command}: {message}'})
        return None

    def result(self, metadata):
        evaluated = list(dict.fromkeys(self.evaluated))
        issues = list({(i['command'], i['code']): i for i in self.issues}.values())
        return {'status': 'error' if issues else 'ok',
                'output': f'{len(issues)} Auffälligkeit(en) erkannt' if issues else
                          f'Keine Auffälligkeiten in {len(evaluated)} ausgewerteten Diagnosebefehlen',
                'issues': issues, 'evaluated_commands': evaluated,
                'skipped_commands': list(dict.fromkeys(self.skipped)),
                'completed_commands': list(dict.fromkeys(self.completed)),
                'command_results': self.log, 'metadata': metadata}
