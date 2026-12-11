"""Cisco-Prüfungen: Befehle, Fallbacks, Ausgabeparser und Scan-Reihenfolge."""
import hashlib
import re
from dataclasses import dataclass

from command_runner import CommandRunner, fallback_command, SUCCESS, NOT_FOUND, FAILED, NEXT_FALLBACK
from network_device import cisco_prompt_mode

# Befehle und Fallbacks
@fallback_command(fallback_id=2, command='show version | include uptime', timeout=20, use_fallback=False, throw_error=True, info='Cisco 3620, CISCO2801, CISCO2811, CISCO2901/K9, WS-C2960X-24PS-L (IOS-abhängig)')
@fallback_command(fallback_id=1, command='show version | include Software', timeout=20, use_fallback=True, throw_error=True, info='Cisco 3620, CISCO2801, CISCO2811, CISCO2901/K9, WS-C2960X-24PS-L (IOS-abhängig)')
@fallback_command(fallback_id=0, command='show version', timeout=75, use_fallback=True, throw_error=True, info='Cisco 3620, CISCO2801, CISCO2811, CISCO2901/K9, WS-C2960X-24PS-L (IOS-abhängig)')
def check_version(fallback_id, command_output):
    if command_output is None:
        return None, 'Keine auswertbare Antwort', NOT_FOUND
    if not re.search(
        r'Cisco\s+(?:IOS|NX-OS|Nexus|Internetwork)|\b(?:IOS XE|IOS XR|NX-OS)\b|'
        r'\buptime is\b|\bSystem image file is\b|\bProcessor board ID\b|'
        r'(?m:^[ \t]*IOS[ \t]+\(tm\)[ \t]+[^\r\n]*?Software)', command_output, re.I,
    ):
        return None, 'Kein erkennbares Cisco-Versionsformat', NEXT_FALLBACK
    reason_line = re.compile(
        r"(?im)^\s*(?:last\s+reload\s+reason|"
        r"system\s+returned\s+to\s+ROM\s+by|"
        r"system\s+restarted\s+by)\s*[:=]?\s*(.+)$"
    )
    abnormal = re.compile(
        r"\b(?:watchdog|crash(?:ed)?|kernel\s+panic|bus\s+error|"
        r"unexpected\s+reset|processor\s+failure|software\s+forced|"
        r"fatal|power\s+failure|uncorrectable\s+error)\b",
        re.I,
    )
    findings = [
        Finding(_short(match.group(1)), key="last_reload")
        for match in reason_line.finditer(command_output)
        if abnormal.search(match.group(1))
    ]
    issues = finding_issues('show version', 'reload_reason', 'Auffälliger letzter Neustart', findings, command_output)
    # Gefilterte Antworten bestätigen die CLI, aber ohne Reload-Zeile
    # kann ein alter Neustartbefund nicht als behoben gelten.
    evaluated = ['show version'] if fallback_id == 0 or reason_line.search(command_output) else []
    return {'issues': issues, 'evaluated_commands': evaluated}, (
        'Auffälligkeiten erkannt' if issues else ('Antwort erfolgreich ausgewertet' if fallback_id == 0
        else 'Cisco-CLI durch kurze Versionsabfrage bestätigt; Neustartgrund nicht vollständig geprüft')), SUCCESS


@fallback_command(fallback_id=1, command='show run | include hostname', regex=r'^hostname\s+([A-Za-z0-9][A-Za-z0-9_.-]{0,79})\s*$', timeout=20, use_fallback=False, info='CISCO2801, CISCO2811, CISCO2901/K9, WS-C2960X-24PS-L (IOS-abhängig); Cisco 3620: IOS-abhängig')
@fallback_command(fallback_id=0, command='show running-config | include ^hostname', regex=r'^hostname\s+([A-Za-z0-9][A-Za-z0-9_.-]{0,79})\s*$', timeout=20, use_fallback=True, info='CISCO2801, CISCO2811, CISCO2901/K9, WS-C2960X-24PS-L (IOS-abhängig); Cisco 3620: IOS-abhängig')
def get_device_hostname(fallback_id, command_output):
    if command_output is None:
        return None, 'Kein Hostname gefunden', NOT_FOUND
    return command_output, 'Hostname gefunden', SUCCESS


@fallback_command(fallback_id=4, command='show system uptime', timeout=20, use_fallback=False, info='Andere Plattformen / IOS-XE; bei den fünf Modellen nicht garantiert')
@fallback_command(fallback_id=3, command='show version | begin uptime', timeout=20, use_fallback=True, info='Cisco 3620, CISCO2801, CISCO2811, CISCO2901/K9, WS-C2960X-24PS-L (IOS-abhängig)')
@fallback_command(fallback_id=2, command='show version | include Uptime', timeout=20, use_fallback=True, info='Cisco 3620, CISCO2801, CISCO2811, CISCO2901/K9, WS-C2960X-24PS-L (IOS-abhängig)')
@fallback_command(fallback_id=1, command='show version | include up for', timeout=20, use_fallback=True, info='Cisco 3620, CISCO2801, CISCO2811, CISCO2901/K9, WS-C2960X-24PS-L (IOS-abhängig)')
@fallback_command(fallback_id=0, command='show version | include uptime', timeout=20, use_fallback=True, info='Cisco 3620, CISCO2801, CISCO2811, CISCO2901/K9, WS-C2960X-24PS-L (IOS-abhängig)')
def get_device_uptime(fallback_id, command_output):
    value = _first(UPTIME_PATTERNS, command_output or '', 180)
    return (value, 'Laufzeit gefunden', SUCCESS) if value else (None, 'Keine Laufzeit gefunden', NEXT_FALLBACK)


@fallback_command(fallback_id=0, command='show inventory', timeout=75, use_fallback=False, info='CISCO2801, CISCO2811, CISCO2901/K9, WS-C2960X-24PS-L (IOS-abhängig); Cisco 3620: IOS-abhängig')
def check_inventory(fallback_id, command_output):
    if command_output is None:
        return None, 'Keine auswertbare Antwort', NOT_FOUND
    if not _INVENTORY_NAME.search(command_output):
        model = _first([r'^\s*(?:PID|Product ID|Model Number)\s*:\s*([\w./-]+)'], command_output)
        serial = _first([r'^\s*(?:System|Chassis) Serial Number\s*:\s*([\w.-]+)'], command_output)
        if model and serial and _device_class(model, ''):
            return {'issues': [], 'evaluated_commands': []}, 'Geräteinventar gefunden; kein Bauteilstatus enthalten', SUCCESS
        return None, 'Keine gültigen Cisco-Inventareinträge erkannt', NEXT_FALLBACK
    groups: list[list[str]] = []
    for line in command_output.splitlines():
        line = line.strip()
        if not line:
            continue
        if _INVENTORY_NAME.search(line) or not groups:
            groups.append([])
        groups[-1].append(line)

    findings: list[Finding] = []
    seen_details: set[str] = set()
    for group in groups:
        name = _inventory_value(_INVENTORY_NAME, group) or "Unbekanntes Bauteil"
        description = _inventory_value(_INVENTORY_DESCR, group)
        pid = _inventory_value(_INVENTORY_PID, group)
        attributes = []
        if description and description != name:
            attributes.append(description)
        if pid and pid.upper() not in {"N/A", "NA"}:
            attributes.append(f"PID: {pid}")
        component = name + (f" ({', '.join(attributes)})" if attributes else "")

        for line in group:
            if (_BAD_STATE.search(line) or _INVENTORY_FAULT.search(line)) and not _NEGATED_FAULT.search(line):
                finding = _short(f"{component} – {line}", 320)
                if finding not in seen_details:
                    seen_details.add(finding)
                    findings.append(Finding(finding, key=name + "|" + pid + "|" + line.split(":", 1)[0].strip().lower()))
    issues = finding_issues('show inventory', 'inventory_fault', 'Hardwarefehler im Inventar', findings, command_output)
    return {'issues': issues, 'evaluated_commands': ['show inventory']}, (
        'Auffälligkeiten erkannt' if issues else 'Antwort erfolgreich ausgewertet'), SUCCESS


@fallback_command(fallback_id=2, command='show version | include cisco', timeout=20, use_fallback=False, info='Cisco 3620, CISCO2801, CISCO2811, CISCO2901/K9, WS-C2960X-24PS-L (IOS-abhängig)')
@fallback_command(fallback_id=1, command='show version | begin Switch Ports', timeout=20, use_fallback=True, info='WS-C2960X-24PS-L')
@fallback_command(fallback_id=0, command='show version | include Model', timeout=20, use_fallback=True, info='Cisco 3620, CISCO2801, CISCO2811, CISCO2901/K9, WS-C2960X-24PS-L (IOS-abhängig)')
def get_device_model(fallback_id, command_output):
    output = _ANSI.sub('', command_output or '')
    value = _first(VERSION_MODEL_PATTERNS, output) or _first(VERSION_FAMILY_MODEL_PATTERNS, output)
    return (value, 'Modell gefunden', SUCCESS) if value else (None, 'Kein Modell gefunden', NEXT_FALLBACK)


@fallback_command(fallback_id=2, command='show license udi', timeout=20, use_fallback=False, info='CISCO2901/K9; WS-C2960X-24PS-L (IOS-abhängig)')
@fallback_command(fallback_id=1, command='show version | include Serial', timeout=20, use_fallback=True, info='Cisco 3620, CISCO2801, CISCO2811, CISCO2901/K9, WS-C2960X-24PS-L (IOS-abhängig)')
@fallback_command(fallback_id=0, command='show version | include Processor', timeout=20, use_fallback=True, info='Cisco 3620, CISCO2801, CISCO2811, CISCO2901/K9, WS-C2960X-24PS-L (IOS-abhängig)')
def get_device_serial(fallback_id, command_output):
    output = _ANSI.sub('', command_output or '')
    if fallback_id in (0, 1):
        value = _first_serial(VERSION_SERIAL_PATTERNS, output)
    else:
        _, value = _license_udi(output)
    if value and len(value) >= 4:
        return value, 'Seriennummer gefunden', SUCCESS
    return None, 'Keine Seriennummer gefunden', NEXT_FALLBACK


@fallback_command(fallback_id=0, command='show version | include image', regex=r'(?i)^\s*(?:System|NXOS)\s+image(?:\s+file)?\s*(?:is\s*)?:?\s*["\']?([^"\'\n]+)', timeout=20, use_fallback=False, info='Cisco 3620, CISCO2801, CISCO2811, CISCO2901/K9, WS-C2960X-24PS-L (IOS-abhängig)')
def get_device_image(fallback_id, command_output):
    return (command_output, 'Aktives Image gefunden', SUCCESS) if command_output else (None, 'Kein Image gefunden', NOT_FOUND)


@fallback_command(fallback_id=1, command='show version | include version', timeout=20, use_fallback=False, info='Cisco 3620, CISCO2801, CISCO2811, CISCO2901/K9, WS-C2960X-24PS-L (IOS-abhängig)')
@fallback_command(fallback_id=0, command='show version | include Version', timeout=20, use_fallback=True, info='Cisco 3620, CISCO2801, CISCO2811, CISCO2901/K9, WS-C2960X-24PS-L (IOS-abhängig)')
def get_device_firmware(fallback_id, command_output):
    value = _first(FIRMWARE_PATTERNS, command_output or '')
    return (value, 'Firmwareversion gefunden', SUCCESS) if value else (None, 'Keine Firmwareversion gefunden', NEXT_FALLBACK)


@fallback_command(fallback_id=1, command='show version | include NXOS', timeout=20, use_fallback=False, info='Cisco 3620, CISCO2801, CISCO2811, CISCO2901/K9, WS-C2960X-24PS-L (IOS-abhängig)')
@fallback_command(fallback_id=0, command='show version | include Software', timeout=20, use_fallback=True, info='Cisco 3620, CISCO2801, CISCO2811, CISCO2901/K9, WS-C2960X-24PS-L (IOS-abhängig)')
def get_device_os(fallback_id, command_output):
    output = _ANSI.sub('', command_output or '')
    for pattern, name in OS_PATTERNS:
        if re.search(pattern, output, re.I):
            return name, 'Betriebssystem gefunden', SUCCESS
    return None, 'Kein Betriebssystem gefunden', NEXT_FALLBACK


@fallback_command(fallback_id=0, command='show platform', timeout=60, use_fallback=False, info='CISCO2801, CISCO2811, CISCO2901/K9, WS-C2960X-24PS-L (plattform-/IOS-abhängig); Cisco 3620: IOS-abhängig')
def get_device_platform(fallback_id, command_output):
    output = _ANSI.sub('', command_output or '')
    value = {}
    model = _first(PLATFORM_MODEL_PATTERNS, output)
    serial = _first_serial(PLATFORM_SERIAL_PATTERNS, output)
    if model:
        value['model'] = model
    if serial and len(serial) >= 4:
        value['serial_number'] = serial
    category = _device_class(model, output)
    if category:
        value['device_type'] = category
    return (value, 'Plattformdaten gefunden', SUCCESS) if value else (None, 'Keine Plattformdaten gefunden', NEXT_FALLBACK)


@fallback_command(fallback_id=2, command='show version | include Cisco IOS', timeout=20, use_fallback=False, info='Cisco 3620, CISCO2801, CISCO2811, CISCO2901/K9, WS-C2960X-24PS-L: IOS-Banner; vollständiges show version bereits geprüft')
@fallback_command(fallback_id=1, command='show version | include Software', timeout=20, use_fallback=True, info='Cisco 3620, CISCO2801, CISCO2811, CISCO2901/K9, WS-C2960X-24PS-L: IOS-Softwarekennung')
@fallback_command(fallback_id=0, command='show version | include image', timeout=20, use_fallback=True, info='Cisco 3620, CISCO2801, CISCO2811, CISCO2901/K9, WS-C2960X-24PS-L: laufendes Image')
def get_device_feature_set(fallback_id, command_output):
    """Image-Typ aus Dateiname oder IOS-Banner; keine Lizenzberechtigung ableiten."""
    raw = _ANSI.sub('', command_output or '')
    names = {'adventerprise': 'Advanced Enterprise Services', 'advipservices': 'Advanced IP Services',
             'advsecurity': 'Advanced Security', 'ipbase': 'IP Base', 'ipvoice': 'IP Voice',
             'spservices': 'SP Services', 'entservices': 'Enterprise Services',
             'enterprise': 'Enterprise', 'ipservices': 'IP Services', 'lanbase': 'LAN Base',
             'lanlite': 'LAN Lite'}
    # Historische Image-Kürzel laut Cisco 3600 Release Notes (12.2 XT/XB)
    # und Cisco Access Routers Quick Reference Guide, S. 28 (12.2T).
    classic_3620 = {
        'i': 'IP', 'is': 'IP Plus', 'ik8s': 'IP Plus IPsec 56',
        'j1s3': 'Enterprise Basic', 'io3': 'IP/FW/IDS', 'd': 'IP/IPX/AT/DEC',
        'ik9s': 'IP Plus IPsec 3DES', 'ik8o3s': 'IP/FW/IDS Plus IPsec 56',
        'ik9o3s': 'IP/FW/IDS Plus IPsec 3DES', 'ds': 'IP/IPX/AT/DEC Plus',
        'do3s': 'IP/IPX/AT/DEC/FW/IDS Plus', 'ix': 'IP/H.323',
        'js': 'Enterprise Plus', 'jsx': 'Enterprise Plus/H.323 MCM',
        'jk8s': 'Enterprise Plus IPsec 56', 'jk9s': 'Enterprise Plus IPsec 3DES',
        'jk8o3s': 'Enterprise/FW/IDS Plus IPsec 56',
        'jk9o3s': 'Enterprise/FW/IDS Plus IPsec 3DES',
        'a3js': 'Enterprise/SNASW Plus', 'a3jk8s': 'Enterprise/SNASW Plus IPsec 56',
        'a3jk9s': 'Enterprise/SNASW Plus IPsec 3DES',
    }
    # Nur die laufende Software, nicht Boot-Konfiguration oder beliebige Dateinamen.
    evidence = re.findall(r'(?im)^[ \t]*System image(?: file)?(?: is|:)[ \t]*([^\r\n]+)', raw)
    evidence += re.findall(r'(?im)^.*(?:Cisco IOS Software|Internetwork Operating System).*?\(([^()\r\n]+)\)', raw)
    # Älteres IOS hat einen separaten 'IOS (tm) ... Software'-Banner.
    evidence += re.findall(r'(?im)^[ \t]*IOS[ \t]+\(tm\)[ \t]+[^\r\n]*?Software[ \t]+\(?((?:C3620)-[a-z0-9]+-[mni][a-z]*)\b', raw)
    for item in evidence:
        match = re.search(r'(?i)\b(c2801|c2800nm|c2900|c2960x|c3620)-([a-z0-9_]+)(?:-[a-z0-9]+)*-[mni][a-z]*(?:[._\s\"\']|$)', item)
        if not match:
            continue
        family, token = (x.lower() for x in match.groups())
        if family == 'c3620':
            if token in classic_3620:
                return classic_3620[token], 'Historisches IOS Feature Set aus laufender Software erkannt', SUCCESS
            continue
        base = re.sub(r'(?:k9|k8)(?:_npe)?$', '', token)
        if base in names:
            return names[base], 'IOS Feature Set aus laufender Software erkannt', SUCCESS
        if family in ('c2900', 'c2960x') and base == 'universal':
            name = 'Universal (K9 NPE)' if token.endswith('k9_npe') else ('Universal (K9)' if token.endswith('k9') else 'Universal')
            return name, 'Universal-Image erkannt; aktive Pakete separat unter Lizenz', SUCCESS
    return None, 'Kein bekanntes IOS-Image-Feature-Set erkannt', NEXT_FALLBACK


@fallback_command(fallback_id=0, command='show license feature', timeout=20, use_fallback=False, info='CISCO2801, CISCO2811: separat lizenzierte Features im laufenden IOS-Image (IOS-abhängig)')
def get_legacy_license_features(fallback_id, command_output):
    value = _no_separate_license(command_output or '')
    if value:
        return value, 'IOS bestätigt: keine separat lizenzierten Features im Image', SUCCESS
    return None, 'Keine eindeutige Aussage zu separat lizenzierten Features', NEXT_FALLBACK


@fallback_command(fallback_id=9, command='show version | begin Technology Package', timeout=20, use_fallback=False, info='CISCO2901/K9: Technology Package Current / Type')
@fallback_command(fallback_id=8, command='show version | include License', timeout=20, use_fallback=True, info='WS-C2960X-24PS-L, CISCO2901/K9: aktuelles License Level')
@fallback_command(fallback_id=7, command='show license right-to-use usage', timeout=20, use_fallback=True, info='WS-C2960X-24PS-L: In-use-Tabelle')
@fallback_command(fallback_id=6, command='show license right-to-use summary', timeout=20, use_fallback=True, info='WS-C2960X-24PS-L: aktuelles License Level und Laufzeit (IOS-abhängig)')
@fallback_command(fallback_id=5, command='show license right-to-use detail', timeout=20, use_fallback=True, info='WS-C2960X-24PS-L: Lizenzdetails (IOS-abhängig)')
@fallback_command(fallback_id=4, command='show license right-to-use', timeout=20, use_fallback=True, info='WS-C2960X-24PS-L: RTU-Tabelle (IOS-abhängig)')
@fallback_command(fallback_id=3, command='show license all', timeout=30, use_fallback=True, info='CISCO2801, CISCO2811, CISCO2901/K9: alle Lizenzblöcke (IOS-abhängig)')
@fallback_command(fallback_id=2, command='show license detail', timeout=30, use_fallback=True, info='CISCO2801, CISCO2811, CISCO2901/K9: detaillierte Lizenzen; ggf. WS-C2960X-24PS-L')
@fallback_command(fallback_id=1, command='show license summary', timeout=20, use_fallback=True, info='IOS/IOS-XE: Lizenzübersicht, nur falls unterstützt')
@fallback_command(fallback_id=0, command='show license', timeout=30, use_fallback=True, info='CISCO2901/K9, WS-C2960X-24PS-L: aktive Lizenz; CISCO2801/2811 oft ohne separate Software Activation')
def get_device_license(fallback_id, command_output):
    records = _license_records(command_output or '')
    value = _license_metadata(records)
    if value and all(value.get(key) for key in ('license_name', 'license_type', 'license_state', 'license_validity')) and all(all(r.get(k) for k in ('license_type', 'license_state', 'license_validity')) for r in records):
        return value, 'Aktive Lizenzangaben vollständig gefunden', SUCCESS
    # Der Runner speichert auch unvollständige Ausgaben. parse_license kombiniert
    # diese anschließend paketbezogen, statt fehlende Angaben zu erfinden.
    return None, 'Lizenzangaben unvollständig; weitere Abfrage' if value else 'Keine aktive Lizenz gefunden', NEXT_FALLBACK


@fallback_command(fallback_id=1, command='show bootvar', timeout=30, use_fallback=False, info='CISCO2801, CISCO2811, CISCO2901/K9 (IOS-abhängig); Cisco 3620: IOS-abhängig')
@fallback_command(fallback_id=0, command='show boot', timeout=30, use_fallback=True, info='WS-C2960X-24PS-L; Router IOS-abhängig; Cisco 3620: IOS-abhängig')
def check_boot(fallback_id, command_output):
    if command_output is None:
        return None, 'Keine auswertbare Antwort', NOT_FOUND
    if not re.search(r'\b(?:boot|bootflash|config-register|configuration register|bootldr)\b', command_output, re.I):
        return None, 'Kein erkennbarer Bootstatus', NEXT_FALLBACK
    command = next(variant.command for variant in check_boot.variants if variant.fallback_id == fallback_id)
    manual_boot = re.search(
        r"(?im)^\s*manual\s+boot\s*[:=]\s*(?:yes|true|enabled|on)\b", command_output
    )
    config_register = re.search(
        r"\b(?:configuration\s+register|config-register)\s+"
        r"(?:is\s+)?(?:set\s+to\s+)?(?:0x)?2142\b",
        command_output,
        re.I,
    )
    boot_error = re.compile(
        r"\b(?:boot\s+(?:image|file)\s+not\s+found|"
        r"failed\s+to\s+(?:boot|load)|unable\s+to\s+(?:boot|load)|"
        r"invalid\s+boot\s+(?:image|file))\b",
        re.I,
    )
    boot_failures = [_short(line) for line in command_output.splitlines() if boot_error.search(line)]
    issues = finding_issues(command, 'manual_boot', 'Manueller Bootmodus ist aktiviert', manual_boot, command_output)
    issues += finding_issues(command, 'config_register_2142', 'Konfigurationsregister 0x2142: Startkonfiguration wird umgangen', config_register, command_output)
    issues += finding_issues(command, 'boot_failure', 'Bootfehler erkannt', boot_failures, command_output)
    return {'issues': issues, 'evaluated_commands': [command]}, (
        'Auffälligkeiten erkannt' if issues else 'Antwort erfolgreich ausgewertet'), SUCCESS

@fallback_command(fallback_id=2, command='show env all', timeout=30, use_fallback=False, info='CISCO2801, CISCO2811, CISCO2901/K9; ältere IOS-Versionen, modellabhängig; Cisco 3620: nur falls IOS/Hardware unterstützt')
@fallback_command(fallback_id=1, command='show environment all', timeout=30, use_fallback=True, info='CISCO2801, CISCO2811, CISCO2901/K9, WS-C2960X-24PS-L (plattform-/IOS-abhängig); Cisco 3620: nur falls IOS/Hardware unterstützt')
@fallback_command(fallback_id=0, command='show environment', timeout=30, use_fallback=True, info='CISCO2801, CISCO2811, CISCO2901/K9, WS-C2960X-24PS-L (plattform-/IOS-abhängig); Cisco 3620: bestätigt für IOS 12.2(8)T5, Power Supply / Board Temperature')
def check_environment(fallback_id, command_output):
    if command_output is None:
        return None, 'Keine auswertbare Antwort', NOT_FOUND
    if not (_ENV_FORMAT.search(command_output) and _ENV_STATE.search(command_output)):
        return None, 'Kein erkennbarer Hardwarestatus', NEXT_FALLBACK
    command = next(variant.command for variant in check_environment.variants if variant.fallback_id == fallback_id)
    findings: list[Finding] = []
    section = ""
    for line in command_output.splitlines():
        clean = line.strip()
        if re.search(r"(?i)^\s*(?:fan|power supply|(?:board\s+|system\s+)?temperature|sensor|psu)(?:s)?\s*(?:status|information)?\s*:?\s*$", clean):
            section = clean.lower()
            continue
        if re.search(r"(?i)\bSys\s+Pwr\b.*\bPoE\s+Pwr\b", clean):
            section = 'power supply'
            continue
        if not clean or re.match(r"^[-=\s]{3,}$", clean):
            continue
        if re.search(r"(?i)\b(?:system\s+)?temperature\s+state\s*:\s*(?:red|yellow)\b", clean):
            findings.append(Finding(_short(clean), key=clean.casefold()))
            continue
        if ('temperature' in section and re.fullmatch(r"(?i)(?:warning|critical|red|yellow|overheating|overtemperature|too hot)\.?", clean)):
            findings.append(Finding(_short(section + " " + clean), key=(section + "|" + clean).casefold()))
            continue
        if (_ENV_FAULT.search(clean) and not _ENV_NOT_INSTALLED.search(clean)
                and not _NEGATED_FAULT.search(clean)
                and (_ENV_COMPONENT.search(clean) or
                     (section and re.search(r"(?i)\b(?:failed|faulty|critical|unhealthy|shutdown|bad|not ok|not functioning|not running)\b", clean)))):
            detail = _short(clean, 320)
            findings.append(Finding(detail, key=(section + "|" + detail).casefold()))
    issues = finding_issues(command, 'environment_health', 'Hardwarezustand auffällig', findings, command_output)
    return {'issues': issues, 'evaluated_commands': [command]}, (
        'Auffälligkeiten erkannt' if issues else 'Antwort erfolgreich ausgewertet'), SUCCESS


@fallback_command(fallback_id=1, command='show env fan', timeout=20, use_fallback=False, info='CISCO2801, CISCO2811, CISCO2901/K9, WS-C2960X-24PS-L (IOS-/modellabhängig); Cisco 3620: nur falls IOS/Hardware unterstützt')
@fallback_command(fallback_id=0, command='show environment fan', timeout=30, use_fallback=True, info='CISCO2801, CISCO2811, CISCO2901/K9, WS-C2960X-24PS-L (plattform-/IOS-abhängig); Cisco 3620: nur falls IOS/Hardware unterstützt')
def check_fans(fallback_id, command_output):
    if command_output is None:
        return None, 'Keine auswertbare Antwort', NOT_FOUND
    if not (_ENV_FORMAT.search(command_output) and _ENV_STATE.search(command_output)):
        return None, 'Kein erkennbarer Hardwarestatus', NEXT_FALLBACK
    command = next(variant.command for variant in check_fans.variants if variant.fallback_id == fallback_id)
    findings: list[Finding] = []
    section = ""
    for line in command_output.splitlines():
        clean = line.strip()
        if re.search(r"(?i)^\s*(?:fan|power supply|(?:board\s+|system\s+)?temperature|sensor|psu)(?:s)?\s*(?:status|information)?\s*:?\s*$", clean):
            section = clean.lower()
            continue
        if re.search(r"(?i)\bSys\s+Pwr\b.*\bPoE\s+Pwr\b", clean):
            section = 'power supply'
            continue
        if not clean or re.match(r"^[-=\s]{3,}$", clean):
            continue
        if re.search(r"(?i)\b(?:system\s+)?temperature\s+state\s*:\s*(?:red|yellow)\b", clean):
            findings.append(Finding(_short(clean), key=clean.casefold()))
            continue
        if ('temperature' in section and re.fullmatch(r"(?i)(?:warning|critical|red|yellow|overheating|overtemperature|too hot)\.?", clean)):
            findings.append(Finding(_short(section + " " + clean), key=(section + "|" + clean).casefold()))
            continue
        if (_ENV_FAULT.search(clean) and not _ENV_NOT_INSTALLED.search(clean)
                and not _NEGATED_FAULT.search(clean)
                and (_ENV_COMPONENT.search(clean) or
                     (section and re.search(r"(?i)\b(?:failed|faulty|critical|unhealthy|shutdown|bad|not ok|not functioning|not running)\b", clean)))):
            detail = _short(clean, 320)
            findings.append(Finding(detail, key=(section + "|" + detail).casefold()))
    issues = finding_issues(command, 'environment_health', 'Hardwarezustand auffällig', findings, command_output)
    return {'issues': issues, 'evaluated_commands': [command]}, (
        'Auffälligkeiten erkannt' if issues else 'Antwort erfolgreich ausgewertet'), SUCCESS


@fallback_command(fallback_id=1, command='show env power', timeout=20, use_fallback=False, info='CISCO2801, CISCO2811, CISCO2901/K9, WS-C2960X-24PS-L (IOS-/modellabhängig); Cisco 3620: nur falls IOS/Hardware unterstützt')
@fallback_command(fallback_id=0, command='show environment power', timeout=30, use_fallback=True, info='CISCO2801, CISCO2811, CISCO2901/K9, WS-C2960X-24PS-L (plattform-/IOS-abhängig); Cisco 3620: nur falls IOS/Hardware unterstützt')
def check_power(fallback_id, command_output):
    if command_output is None:
        return None, 'Keine auswertbare Antwort', NOT_FOUND
    if not (_ENV_FORMAT.search(command_output) and _ENV_STATE.search(command_output)):
        return None, 'Kein erkennbarer Hardwarestatus', NEXT_FALLBACK
    command = next(variant.command for variant in check_power.variants if variant.fallback_id == fallback_id)
    findings: list[Finding] = []
    section = ""
    for line in command_output.splitlines():
        clean = line.strip()
        if re.search(r"(?i)^\s*(?:fan|power supply|(?:board\s+|system\s+)?temperature|sensor|psu)(?:s)?\s*(?:status|information)?\s*:?\s*$", clean):
            section = clean.lower()
            continue
        if re.search(r"(?i)\bSys\s+Pwr\b.*\bPoE\s+Pwr\b", clean):
            section = 'power supply'
            continue
        if not clean or re.match(r"^[-=\s]{3,}$", clean):
            continue
        if re.search(r"(?i)\b(?:system\s+)?temperature\s+state\s*:\s*(?:red|yellow)\b", clean):
            findings.append(Finding(_short(clean), key=clean.casefold()))
            continue
        if ('temperature' in section and re.fullmatch(r"(?i)(?:warning|critical|red|yellow|overheating|overtemperature|too hot)\.?", clean)):
            findings.append(Finding(_short(section + " " + clean), key=(section + "|" + clean).casefold()))
            continue
        if (_ENV_FAULT.search(clean) and not _ENV_NOT_INSTALLED.search(clean)
                and not _NEGATED_FAULT.search(clean)
                and (_ENV_COMPONENT.search(clean) or
                     (section and re.search(r"(?i)\b(?:failed|faulty|critical|unhealthy|shutdown|bad|not ok|not functioning|not running)\b", clean)))):
            detail = _short(clean, 320)
            findings.append(Finding(detail, key=(section + "|" + detail).casefold()))
    issues = finding_issues(command, 'environment_health', 'Hardwarezustand auffällig', findings, command_output)
    return {'issues': issues, 'evaluated_commands': [command]}, (
        'Auffälligkeiten erkannt' if issues else 'Antwort erfolgreich ausgewertet'), SUCCESS


@fallback_command(fallback_id=1, command='show env temperature', timeout=20, use_fallback=False, info='CISCO2801, CISCO2811, CISCO2901/K9, WS-C2960X-24PS-L (IOS-/modellabhängig); Cisco 3620: nur falls IOS/Hardware unterstützt')
@fallback_command(fallback_id=0, command='show environment temperature', timeout=30, use_fallback=True, info='CISCO2801, CISCO2811, CISCO2901/K9, WS-C2960X-24PS-L (plattform-/IOS-abhängig); Cisco 3620: nur falls IOS/Hardware unterstützt')
def check_temperature(fallback_id, command_output):
    if command_output is None:
        return None, 'Keine auswertbare Antwort', NOT_FOUND
    if not (_ENV_FORMAT.search(command_output) and _ENV_STATE.search(command_output)):
        return None, 'Kein erkennbarer Hardwarestatus', NEXT_FALLBACK
    command = next(variant.command for variant in check_temperature.variants if variant.fallback_id == fallback_id)
    findings: list[Finding] = []
    section = ""
    for line in command_output.splitlines():
        clean = line.strip()
        if re.search(r"(?i)^\s*(?:fan|power supply|(?:board\s+|system\s+)?temperature|sensor|psu)(?:s)?\s*(?:status|information)?\s*:?\s*$", clean):
            section = clean.lower()
            continue
        if re.search(r"(?i)\bSys\s+Pwr\b.*\bPoE\s+Pwr\b", clean):
            section = 'power supply'
            continue
        if not clean or re.match(r"^[-=\s]{3,}$", clean):
            continue
        if re.search(r"(?i)\b(?:system\s+)?temperature\s+state\s*:\s*(?:red|yellow)\b", clean):
            findings.append(Finding(_short(clean), key=clean.casefold()))
            continue
        if ('temperature' in section and re.fullmatch(r"(?i)(?:warning|critical|red|yellow|overheating|overtemperature|too hot)\.?", clean)):
            findings.append(Finding(_short(section + " " + clean), key=(section + "|" + clean).casefold()))
            continue
        if (_ENV_FAULT.search(clean) and not _ENV_NOT_INSTALLED.search(clean)
                and not _NEGATED_FAULT.search(clean)
                and (_ENV_COMPONENT.search(clean) or
                     (section and re.search(r"(?i)\b(?:failed|faulty|critical|unhealthy|shutdown|bad|not ok|not functioning|not running)\b", clean)))):
            detail = _short(clean, 320)
            findings.append(Finding(detail, key=(section + "|" + detail).casefold()))
    issues = finding_issues(command, 'environment_health', 'Hardwarezustand auffällig', findings, command_output)
    return {'issues': issues, 'evaluated_commands': [command]}, (
        'Auffälligkeiten erkannt' if issues else 'Antwort erfolgreich ausgewertet'), SUCCESS


@fallback_command(fallback_id=0, command='show logging profile hardware-diagnostics', timeout=30, use_fallback=False, info='Andere Plattformen / IOS-XE; bei den fünf Modellen nicht garantiert')
def check_hardware_log(fallback_id, command_output):
    if command_output is None:
        return None, 'Keine auswertbare Antwort', NOT_FOUND
    severe_syslog = re.compile(r"%[\w-]+-[0-3]-[\w-]+\s*:", re.I)
    fault_words = re.compile(
        r"\b(?:errors?|critical|fatal|failed|failures?|faults?|faulty|"
        r"crashed|kernel\s+panic|overheating|overtemperature)\b",
        re.I,
    )
    findings = []
    for line in command_output.splitlines():
        line = line.strip()
        if not line:
            continue
        if severe_syslog.search(line) or (
            fault_words.search(line) and not _NEGATED_FAULT.search(line)
        ):
            findings.append(_short(line))
    issues = finding_issues('show logging profile hardware-diagnostics', 'hardware_log', 'Hardware-Log (evtl. historisch)', findings, command_output)
    return {'issues': issues, 'evaluated_commands': ['show logging profile hardware-diagnostics']}, (
        'Auffälligkeiten erkannt' if issues else 'Antwort erfolgreich ausgewertet'), SUCCESS


@fallback_command(fallback_id=0, command='show platform software', timeout=30, use_fallback=False, info='Andere Plattformen / IOS-XE; bei den fünf Modellen nicht garantiert')
def check_processes(fallback_id, command_output):
    if command_output is None:
        return None, 'Keine auswertbare Antwort', NOT_FOUND
    fatal = re.compile(
        r"\b(?:segmentation\s+fault|kernel\s+panic|out\s+of\s+memory|"
        r"oom\s+killer|process\s+crashed|process\s+failed)\b",
        re.I,
    )
    findings = [
        _short(line)
        for line in command_output.splitlines()
        if _BAD_STATE.search(line) or fatal.search(line)
    ]
    issues = finding_issues('show platform software', 'process_problem', 'Problematischer Systemprozess', findings, command_output)
    return {'issues': issues, 'evaluated_commands': ['show platform software']}, (
        'Auffälligkeiten erkannt' if issues else 'Antwort erfolgreich ausgewertet'), SUCCESS


@fallback_command(fallback_id=0, command='show platform software status control-processor', timeout=30, use_fallback=False, info='Andere Plattformen / IOS-XE; bei den fünf Modellen nicht garantiert')
def check_control_processor(fallback_id, command_output):
    if command_output is None:
        return None, 'Keine auswertbare Antwort', NOT_FOUND
    health_pattern = re.compile(
        r"^\s*(?:load\s+average|memory\s*(?:\([^)]*\))?)\s*:\s*"
        r"(?:unhealthy|not\s+healthy|warning|critical|degraded|failed)\b",
        re.I,
    )
    processor = re.compile(
        r"^\s*(?:\d+-)?(?:RP|ESP|SIP|FP|F)[\w/-]*\s*:\s*"
        r"(?:offline|down|failed|faulty|crashed|not\s+online)\b",
        re.I,
    )
    # Keine frei erfundenen Prozentgrenzwerte: Cisco bewertet die Health-Daten.
    findings = [
        Finding(_short(line), key=(line.split(":", 1)[0].strip().lower() if ":" in line else line.strip().lower()))
        for line in command_output.splitlines()
        if health_pattern.search(line) or _BAD_STATE.search(line) or processor.search(line)
    ]
    issues = finding_issues('show platform software status control-processor', 'control_processor_health', 'Control-Processor meldet Fehlerzustand', findings, command_output)
    return {'issues': issues, 'evaluated_commands': ['show platform software status control-processor']}, (
        'Auffälligkeiten erkannt' if issues else 'Antwort erfolgreich ausgewertet'), SUCCESS


# Neue allgemeine Prüfungen hier eintragen. Die Liste legt nur die Reihenfolge fest.
CHECKS = [check_boot, check_hardware_log, check_processes, check_control_processor]


# Gemeinsame Befundformatierung und Regexe
@dataclass(frozen=True)
class Finding:
    """Ein konkreter Fehler mit einer optionalen, stabilen Objekt-Identität."""
    detail: str
    key: str = ""


def _short(text: str, limit: int = 220) -> str:
    """Einzeilige Nachricht für JSON und Website-Issue."""
    return " ".join(str(text).split())[:limit]


def finding_issues(command, code, message, result, output):
    """Formatiert einen oder mehrere Befunde mit stabilen IDs für die Datenbank."""
    if result is None or result is False:
        return []
    if result is True:
        result = Finding("")
    if isinstance(result, re.Match):
        begin = output.rfind("\n", 0, result.start()) + 1
        end = output.find("\n", result.end())
        result = output[begin:end if end >= 0 else len(output)]
    if isinstance(result, (str, Finding)):
        result = [Finding(result) if isinstance(result, str) else result]
    elif isinstance(result, list):
        result = [Finding(item, key=item) if isinstance(item, str) else item for item in result]
    else:
        raise TypeError("Ungültiger Befundtyp")
    issues = []
    for item in result:
        suffix = "." + hashlib.sha256(item.key.encode("utf-8")).hexdigest()[:16] if item.key else ""
        issues.append({"command": command, "code": code + suffix,
                       "message": message, "details": _short(item.detail, 600)})
    return issues


# Gemeinsam genutzte Regexe.
_BAD_STATE = re.compile(
    r"\b(?:status|state)\s*[:=]\s*(?:unhealthy|not\s+healthy|warning|"
    r"critical|degraded|failed|faulty|crashed|offline|down|stopped|"
    r"dead|zombie|not\s+running)\b",
    re.I,
)
_NEGATED_FAULT = re.compile(
    r"\b(?:no|zero|0)\s+(?:[a-z][\w-]*\s+){0,3}"
    r"(?:errors?|failures?|faults?|critical\s+events?)\b|"
    r"\b(?:errors?|failures?|faults?)\s*[:=]\s*0\b|"
    r"\b(?:passed|pass|success(?:ful)?|cleared|resolved|recovered)\b",
    re.I,
)


_ENV_FORMAT = re.compile(r"\b(?:fan(?:s|tray|\d+)?|power\s*supply|power(?=\s+(?:is|status|state))|sys\s+pwr|psu|ps\d+|temperature|temp|thermal|sensor)\b", re.I)
_ENV_COMPONENT = re.compile(
    r"\b(?:fan(?:s|tray|\d+)?|lüfter|power\s*supply|power(?=\s+(?:is|status|state))|sys\s+pwr|psu|ps\d+|"
    r"temperature|temp(?:erature)?|thermal|sensor|netzteil)\b", re.I
)
_ENV_FAULT = re.compile(
    r"\b(?:fail(?:ed|ure)?|fault(?:y)?|critical|overheat(?:ing)?|"
    r"overtemperature|shutdown|not\s+operational|unhealthy|"
    r"bad|not\s+ok|not\s+healthy|not\s+functioning|not\s+running|over\s*temp(?:erature)?)\b", re.I
)
_ENV_STATE = re.compile(r"(?im)^(?![^\r\n]*\bthreshold\b)[^\r\n]*\b(?:ok|good|normal|green|yellow|red|healthy|operational|"
                        r"present|absent|not installed|not applicable|n/a|failed|failure|faulty|fault|"
                        r"critical|warning|unhealthy|shutdown|bad|overheating|overtemperature|not functioning|not running|not ok)\b", re.I)
_ENV_NOT_INSTALLED = re.compile(
    r"\b(?:not\s+present|not\s+installed|unpopulated|empty\s+slot|"
    r"absent|not\s+applicable|n/?a)\b", re.I
)

_INVENTORY_NAME = re.compile(r'^\s*NAME\s*:\s*(?:"([^"]+)"|([^,\r\n]+))', re.I | re.M)
_INVENTORY_DESCR = re.compile(r'\bDESCR\s*:\s*(?:"([^"]+)"|([^,\r\n]+))', re.I)
_INVENTORY_PID = re.compile(r'\bPID\s*:\s*([^,\s]+)', re.I)
_INVENTORY_FAULT = re.compile(
    # `Critical` ohne zugehörigen Zustand ist z.B. auch der Name eines
    # IOS-Prozesses (`47 ... Critical Bkgnd`), kein Hardwaredefekt.
    r"\b(?:failed|faulty|crashed|unhealthy|defective|critical\s+(?:failure|error|fault))\b", re.I
)


def _inventory_value(pattern: re.Pattern[str], lines: list[str]) -> str:
    for line in lines:
        match = pattern.search(line)
        if match:
            return _short(next((part for part in match.groups() if part), ""), 90)
    return ""

# Lizenzdaten
_NAME_LABELS = {
    "lanbase": "LAN Base", "lanlite": "LAN Lite", "ipbase": "IP Base",
    "ipservices": "IP Services", "advipservices": "Advanced IP Services",
    "ipbasek9": "IP Base (K9)", "securityk9": "Security (K9)",
    "uck9": "Unified Communications (K9)", "datak9": "Data (K9)",
    "network-essentials": "Network Essentials",
    "network-advantage": "Network Advantage",
    "dna-essentials": "DNA Essentials", "dna-advantage": "DNA Advantage",
}


def _license_short(value: str, maxlen: int = 120) -> str:
    # Keine ungeprüften Steuerzeichen oder beliebig langen CLI-Texte in die DB.
    return " ".join(_ANSI.sub("", value).split())[:maxlen]


def _display_name(value: str) -> str:
    value = _license_short(value)
    return _NAME_LABELS.get(value.lower(), value)


def _value(label: str, body: str) -> str:
    found = re.search(rf"(?im)^\s*{label}\s*:\s*([^\r\n]+)", body)
    return _license_short(found.group(1)) if found else ""


def _is_in_use(state: str) -> bool:
    # `Not in Use` darf nicht durch das enthaltene `In Use` matchen.
    return bool(re.search(r"\bin\s+use\b", state, re.I) and not
                re.search(r"\bnot\s+in\s+use\b", state, re.I))


def _license_records(raw: str) -> list[dict[str, str]]:
    raw = _ANSI.sub('', raw)
    records = []

    def add(name, kind='', state='', period=''):
        if not name or name.lower() in ('none', 'n/a', 'unknown', 'not applicable', 'disable', 'disabled'):
            return
        record = {'license_name': _display_name(name)}
        if kind and kind.lower() != 'none':
            record['license_type'] = _license_short(kind)
        if state:
            record['license_state'] = _license_short(state)
        if kind.lower() == 'permanent' and (not period or re.fullmatch(r'(?i)0\s+minutes?\s+0\s+seconds?', period)):
            period = 'Permanent'
        if period:
            record['license_validity'] = _license_short(period)
        records.append(record)

    # Klassische Index-Blöcke, einschließlich separater License-Name-Zeile.
    starts = list(re.finditer(r'(?im)^[ \t]*Index(?:[ \t]*:[ \t]*|[ \t]+)\d+\s+(?:Feature|License\s+Name)\s*:[ \t]*([^\r\n]+)', raw))
    for pos, match in enumerate(starts):
        block = raw[match.end():starts[pos + 1].start() if pos + 1 < len(starts) else len(raw)]
        state = _value(r'License\s+State', block)
        if _is_in_use(state):
            add(_license_short(re.split(r'(?i)\s+Version\s*:', match.group(1), maxsplit=1)[0]), _value(r'License\s+Type', block), state,
                _value(r'Period\s+left', block) or _value(r'Evaluation\s+period\s+left', block))

    current = _value(r'License Level In Use', raw)
    if current:
        names = re.split(r'(?i)\s+addon\s*:\s*', current)
        for name in names:
            name = name.strip()
            row = re.search(r'(?im)^[ \t]*' + re.escape(name) + r'[ \t]+(Permanent|Evaluation|Subscription|Trial)[ \t]*([^\r\n]*)', raw)
            add(name, row.group(1) if row else '', 'In Use', row.group(2).strip() if row else '')

    # RTU: In-Use-Spalte explizit auswerten, usage-duration ist keine Restlaufzeit.
    lines = raw.splitlines()
    for index, line in enumerate(lines):
        if 'license name' not in line.lower() or 'in-use' not in line.lower():
            continue
        trailing_eula = 'eula' in line.lower().split('in-use')[-1]
        for row in lines[index + 1:]:
            fields = row.split()
            if fields and fields[0].isdigit():
                fields.pop(0)
            if len(fields) < 3 or not re.fullmatch(r'[A-Za-z][\w.-]{1,60}', fields[0]):
                continue
            kind = fields[1]
            if re.fullmatch(r'(?i)permanent|evaluation|eval|subscription|right.to.use|trial', kind) and fields[-2 if trailing_eula else -1].lower() in ('yes', 'true', 'in-use'):
                add(fields[0], kind, 'Active, In Use')

    # ISR G2: ausschließlich Current, niemals Next reboot; None ist nicht aktiv.
    if re.search(r'(?im)^.*Technology Package License Information', raw):
        for match in re.finditer(r'(?im)^[ \t]*(ipbase|security|data|uc|appx)[ \t]+([\w.-]+)[ \t]+(Permanent|Evaluation(?:[ \t]+RightToUse)?|EvalRightToUse|RightToUse|Subscription|None)[ \t]+[\w.-]+[ \t]*$', raw):
            add(match.group(2), match.group(3), 'In Use')

    if re.search(r'(?im)^\s*License Usage\s*:', raw):
        section = re.split(r'(?im)^\s*License Usage\s*:\s*', raw, maxsplit=1)[-1]
        for line in section.splitlines():
            found = re.search(r'(?i)\b(network-(?:essentials|advantage)|dna-(?:essentials|advantage))\b.*\bIN\s+USE\b', line)
            if found and not re.search(r'\bNOT\s+IN\s+USE\b', line, re.I):
                add(found.group(1), state='In Use')

    name = _value(r'License\s+Level', raw)
    if name and not records:
        kind = _value(r'License\s+Type', raw)
        add(name, kind)
    return records


def _merge_license_records(records):
    merged = {}
    for record in sorted(records, key=lambda r: not bool(r.get('license_state'))):
        name = record['license_name'].casefold()
        entry = merged.setdefault(name, {})
        for key, value in record.items():
            entry.setdefault(key, value)
    # Belegte aktive Pakete haben Vorrang gegenüber nur benanntem Level.
    active = [r for r in merged.values() if r.get('license_state')]
    return active or list(merged.values())


def _license_metadata(records):
    records = _merge_license_records(records)
    if not records:
        return {}
    if len(records) == 1:
        return records[0]
    result = {}
    # Bestehendes DB-Schema hat vier Textfelder mit je 120 Zeichen. Bei mehreren
    # Paketen gleiche Reihenfolge in allen Feldern; unbekannt bleibt sichtbar.
    for key in ('license_name', 'license_type', 'license_state', 'license_validity'):
        if any(r.get(key) for r in records):
            value = ' | '.join(r.get(key, '—') for r in records)
            result[key] = value if len(value) <= 120 else value[:115] + ' […]'
    return result


def _no_separate_license(raw: str) -> dict[str, str]:
    # Explizite Negativaussage ist ein Befund, nicht ein CLI-Fehler.
    # Keine rechtliche Lizenz oder Dauer aus dem Image ableiten.
    if re.search(r'(?im)^[ \t]*(?:%[ \t]*)?No features are licensed in this image[ \t]*\.?[ \t]*$', _ANSI.sub('', raw)):
        return {
            'license_name': 'Keine separat lizenzierten Features',
            'license_type': 'Keine separate Feature-Lizenz im Image',
            'license_state': 'Vom IOS bestätigt',
            'license_validity': 'Nicht anwendbar (separate Feature-Lizenz)',
        }
    return {}


def _classic_image_license(version: str) -> dict[str, str]:
    """Confirmed fixed 3620 images or 2800 images from before Software Activation.

    This is a technical inference, not proof of purchase or license validity.
    """
    firmware = _first(FIRMWARE_PATTERNS, version)
    old = re.fullmatch(r'12\.4\((\d+)\)[A-Z0-9]*', firmware or '', re.I)
    feature, _, _ = get_device_feature_set(0, version)
    # 3620: nur belegte aktive Image-Kennung, niemals ROM- oder Boot-Variable.
    # Verwende dafür denselben Parser mit auf 3620 begrenzten Eingabezeilen.
    legacy_3620 = '\n'.join(line for line in version.splitlines()
                             if re.match(r'(?i)^[ \t]*(?:System image|IOS[ \t]+\(tm\)|Cisco IOS Software)', line)
                             and re.search(r'(?i)\bc3620-', line))
    classic_3620, _, _ = get_device_feature_set(0, legacy_3620)
    if not (classic_3620 or (old and int(old.group(1)) < 15 and feature and not feature.startswith('Universal')
            and re.search(r'(?im)^.*(?:System image|Cisco IOS Software|Internetwork Operating System).*\b(?:c2801|c2800nm)-', version))):
        return {}
    return {
        'license_name': 'Keine separate IOS-Feature-Lizenz ermittelbar',
        'license_type': 'Klassisches IOS-Image (imagebasiert)',
        'license_state': 'Feature Set in Verwendung (aus IOS-Image)',
        'license_validity': 'Nicht aus dem IOS-Image ermittelbar',
    }


def parse_license(outputs: dict[str, str]) -> dict[str, str]:
    records = []
    for variant in get_device_license.variants:
        raw = outputs.get(variant.command)
        if isinstance(raw, str):
            records.extend(_license_records(raw))
    records.extend(_license_records(_version_output(outputs)))
    # Positive Lizenzdaten haben Vorrang; nur eine ausdrückliche Antwort
    # auf show license feature darf den negativen Befund liefern.
    return (_license_metadata(records) or _no_separate_license(outputs.get('show license feature', '') or '')
            or _classic_image_license(_version_output(outputs)))


# Geräteinformationen
_ANSI = re.compile(r"\x1b\[[0-9;]*[A-Za-z]")
_INVALID = {"", "N/A", "NA", "NONE", "NULL", "UNKNOWN", "UNAVAILABLE", "NOT AVAILABLE", "-", "0"}


def _clean(value: str, limit: int = 120) -> str:
    value = _ANSI.sub("", str(value))
    value = "".join(char for char in value if char.isprintable() and char != "\x7f")
    value = " ".join(value.split())
    return value[:limit].strip().strip(" \"',;")


def _valid(value: str, limit: int = 120) -> str:
    value = _clean(value, limit)
    return value if value.upper() not in _INVALID else ""


def _first(patterns: list[str], output: str, limit: int = 120) -> str:
    for pattern in patterns:
        match = re.search(pattern, output, re.I | re.M)
        if match:
            for group in match.groups():
                if group is not None:
                    found = _valid(group, limit)
                    if found:
                        return found
    return ""


def _valid_serial(value: str) -> str:
    value = value.strip().strip("\"'")
    if not re.fullmatch(r"[A-Za-z0-9][A-Za-z0-9_./-]{3,119}", value):
        return ""
    if re.fullmatch(r"(?:0+|F{4,}|N/?A|NONE|NULL|UNKNOWN|UNDEFINED|UNAVAILABLE|NOT[-_]?AVAILABLE|NOLICENSE|1234567890)", value, re.I):
        return ""
    return value


def _first_serial(patterns: list[str], output: str) -> str:
    for pattern in patterns:
        for match in re.finditer(pattern, output, re.I | re.M):
            value = _valid_serial(match.group(1))
            if value:
                return value
    return ""


def _prompt_hostname(prompt: str) -> str:
    prompt = _ANSI.sub("", prompt).replace("\x00", "").replace("\x08", "").strip()
    match = re.fullmatch(
        r"([A-Za-z0-9][A-Za-z0-9_.-]{0,79})(?:\([^\r\n)]{1,60}\))?[#>]",
        prompt,
    )
    return match.group(1) if match else ""


def _inventory_main_unit(output: str) -> tuple[str, str, str]:
    """PID, SN und Beschreibung des Hauptgeräts (nicht eines Einschubmoduls)."""
    blocks = re.split(r"(?=^\s*NAME\s*:\s*)", output, flags=re.I | re.M)
    best = (-10000, "", "", "")
    for block in blocks:
        if not re.match(r"^\s*NAME\s*:", block, re.I):
            continue
        name = _first([r'^\s*NAME\s*:\s*"([^"]+)"', r'^\s*NAME\s*:\s*([^,\r\n]+)'], block)
        description = _first([r'\bDESCR\s*:\s*"([^"]+)"', r'\bDESCR\s*:\s*([^\r\n]+)'], block, 200)
        pid = _first([r'\bPID\s*:\s*([^,\s\r\n]+)', r'\bProduct\s+ID\s*:\s*([^,\s\r\n]+)'], block)
        sn = _first_serial([r'\b(?:SN|Serial[ \t]+Number)[ \t]*:[ \t]*([^,\s]+)'], block)
        if not pid and not sn:
            continue
        label = f"{name} {description}"
        rank = 0
        if re.search(r"\b(chassis|system|switch\s*\d*|router|base unit|fixed chassis|stack)\b", label, re.I):
            rank += 90
        if name.strip().lower() in ("1", "0", "switch 1", "switch 0"):
            rank += 75
        if re.search(r"\b(fan|power|psu|sfp|transceiver|module|line card|interface|uplink|port adapter|supply|gbic|stackwise|cable)\b", label, re.I):
            rank -= 170
        if _device_class(pid, ""):
            rank += 35
        if sn:
            rank += 7
        # Ein ausschließlich erkanntes Netzteil/SFP darf nicht als Gerät gespeichert werden.
        if rank < 0:
            continue
        if rank > best[0]:
            best = (rank, pid, sn, description)
    return best[1], best[2], best[3]


def _license_udi(output: str) -> tuple[str, str]:
    """Cisco UDI-Formate aus IOS/IOS-XE (Modell/Seriennummer)."""
    pid = _first([r'\bPID\s*:\s*([A-Za-z0-9][A-Za-z0-9._/-]+)'], output)
    sn = _first_serial([r'\bSN[ \t]*:[ \t]*([^,\s]+)'], output)
    if pid or sn:
        return pid, sn
    # CLI-Tabelle: Device#  PID  SN  UDI / *0  C9300-48P  FOC...  ...
    for line in output.splitlines():
        match = re.match(r'^\s*(?:\*?\d+|Device\s+\d+)\s+([\w./-]{4,})\s+([\w.-]{5,})\b', line, re.I)
        if match:
            candidate_pid, candidate_sn = match.groups()
            if candidate_pid.lower() not in ("device", "pid", "model"):
                return _valid(candidate_pid), _valid_serial(candidate_sn)
    return "", ""


def _device_class(model: str, evidence: str) -> str:
    """Familien-basierte Einordnung statt starrer Liste einzelner Geräte."""
    model = _clean(model).upper()
    # Cisco-CLI-Ausgaben liefern Modellnummern teils mit Cisco-Präfix, z.B.
    # "CISCO2901/K9" oder "cisco C9300-48P". Das ist keine neue Plattform.
    model = re.sub(r"^CISCO[\s_-]*(?=(?:[0-9]|[A-Z]+[0-9]))", "", model)
    if re.fullmatch(r"(?:IOSV(?:[-_]?L2)|VIOS[-_]?L2)", model) or re.search(r"\b(?:VIOS[-_]?L2|IOSV[-_]?L2)\b", evidence, re.I):
        return "Switch"
    if re.fullmatch(r"(?:IOSV|VIOS)", model):
        return "Router"
    if re.match(r"^(?:C9800|AIR-|WLC|ASA|FPR|FIREPOWER|WSA|ESA)", model):
        return "Sonstiges"
    if re.match(
        r"^(?:WS-C|C(?:9[23456]00|1000|2950|2960|3550|3560|3650|3750|3850|4500|6500)"
        r"|IE[-0-9]|CBS|SG[0-9]|SF[0-9]|N[3579]K[-0-9]|NEXUS|CATALYST)", model
    ):
        return "Switch"
    if re.match(
        r"^(?:ISR|ASR|NCS|CRS|IR[-0-9]|C(?:8[0235]00|1[012][0-9]{2})"
        r"|(?:8[0-9]{2}|1[89][0-9]{2}|2[89][0-9]{2}|C?3620(?:$|[/_-])|3[89][0-9]{2}"
        r"|4[34][0-9]{2}|72[0-9]{2}))", model
    ):
        return "Router"
    if re.search(r"\b(?:wireless lan controller|access point|firepower|adaptive security appliance)\b", evidence, re.I):
        return "Sonstiges"
    if re.search(
        r"\b(?:catalyst|nexus)\b[^\r\n]{0,80}\b(?:switch|switching)\b"
        r"|\bSwitch\s+Ports\s+Model\b|\b(?:layer\s*[23]|L[23])\s+switch\b"
        r"|\b(?:ethernet|multilayer)\s+switch\b", evidence, re.I
    ):
        return "Switch"
    if re.search(
        r"\b(?:integrated services router|aggregation services router|edge router|router chassis)\b",
        evidence, re.I
    ):
        return "Router"
    return ""


def _version_output(outputs: dict[str, str]) -> str:
    """Show-Version-Ausgaben auch aus kurzen Pipe-Fallbacks zusammenführen."""
    chunks = [outputs.get("show version", "") or ""]
    chunks.extend(value for cmd, value in outputs.items()
                  if cmd.lower().strip().startswith("show version |") and isinstance(value, str))
    return _ANSI.sub("", "\n".join(chunks))


FIRMWARE_PATTERNS = [
        r'^\s*IOS[ \t]+\(tm\)[ \t]+[^\r\n]*?\bVersion[ \t]+([^,\s\r\n]+)',
        r'Cisco\s+IOS(?:\s*[- ]\s*XE)?\s+Software[^\r\n]*?\bVersion\s+([^,\s\r\n]+)',
        r'Cisco\s+IOS\s*[- ]\s*XE\s+Software\s*,?\s*Version\s+([^,\s\r\n]+)',
        r'^\s*Cisco\s+IOS-XE\s+software,\s*Version\s+([^,\s\r\n]+)',
        r'^\s*NXOS:\s*version\s+([^\s\r\n]+)',
        r'^\s*system:\s+version\s+([^\s\r\n]+)',
        r'^\s*(?:Software|Firmware)\s+Version\s*:\s*([^\s\r\n]+)',
        r'^\s*Cisco\s+IOS\s+XR\s+Software[^\r\n]*?\bVersion\s+([^,\s\r\n]+)',
        r'^\s*(?:Cisco\s+)?(?:IOS\s*XR|IOS-XR|IOS\s*XE|IOS-XE)\s+Software\s*,?\s*Version\s+([^,\s\r\n]+)',
        r'^\s*system\s+version\s*:\s*([^,\s\r\n]+)',
    ]

UPTIME_PATTERNS = [
    r"^[^\r\n]*?\b(?:uptime\s+(?:is|=)|up\s+for|has\s+been\s+up\s+for)\s*:?\s*([0-9][^\r\n]*)",
    r"^\s*(?:(?:system|kernel|device|router|switch)\s+)?uptime\s*[:=]\s*([0-9][^\r\n]*)",
    r"^\s*(?:system|kernel|device)\s+up\s+time\s*[:=]\s*([0-9][^\r\n]*)",
]

VERSION_MODEL_PATTERNS = [
    r'^\s*(?:Model\s+[Nn]umber|Model\s+[Nn]ame|Chassis\s+[Tt]ype|Platform|Product\s+ID)\s*:\s*([A-Za-z0-9][\w./-]+)',
    r'^\s*cisco\s+([A-Za-z0-9][\w./-]+)\s+\([^\r\n)]+\)\s+(?:with\b|processor\b)',
    r'^\s*cisco\s+([A-Za-z0-9][\w./-]+)\s+processor\b',
    r'^\s*\*?\s*\d+\s+\d+\s+([A-Za-z0-9][\w./-]+)\s+\S+\s+\S+',
]

PLATFORM_MODEL_PATTERNS = [
    r'^\s*(?:Model(?:\s+[Nn]umber|\s+[Nn]ame)?|Chassis\s+[Tt]ype|Platform|PID|Product\s+ID)\s*:\s*([A-Za-z0-9][\w./-]+)',
]

VERSION_FAMILY_MODEL_PATTERNS = [r'\b(?:Catalyst|Nexus)\s+([0-9]{3,5}[A-Za-z0-9-]*)\s+(?:Series|Switch)']

VERSION_SERIAL_PATTERNS = [
    r'^[ \t]*(?:Chassis|System)[ \t]+Serial[ \t]+(?:Number|No\.?)[ \t]*:[ \t]*([^,\s]+)',
    r'^[ \t]*Processor[ \t]+board[ \t]+ID(?:[ \t]*:[ \t]*|[ \t]+)([^,\s]+)',
    r'^[ \t]*(?:Mainboard|Baseboard|Motherboard)[ \t]+Serial[ \t]+(?:Number|No\.?)[ \t]*:[ \t]*([^,\s]+)',
    r'^[ \t]*Serial[ \t]+(?:Number|No\.?)[ \t]*:[ \t]*([^,\s]+)',
]

PLATFORM_SERIAL_PATTERNS = [
    r'^[ \t]*(?:(?:System|Chassis)[ \t]+)?(?:SN|Serial[ \t]+(?:Number|No\.?))[ \t]*:[ \t]*([^,\s]+)',
]

OS_PATTERNS = (
    (r"\b(?:IOS\s*[- ]\s*XR|IOSXR)\b", "Cisco IOS XR"),
    (r"\b(?:IOS\s*[- ]\s*XE|IOSXE)\b", "Cisco IOS XE"),
    (r"\bNX[- ]?OS\b|\bNXOS\b", "Cisco NX-OS"),
    (r"\bCisco\s+IOS\b|\bInternetwork Operating System\b|(?m:^[ \t]*IOS[ \t]+\(tm\))", "Cisco IOS"),
)

def extract_device_metadata(outputs: dict[str, str], prompt: str = "") -> dict[str, str]:
    """Nur verifizierbare Attribute melden. Bei gesperrten Befehlen bleiben Felder leer."""
    version = _version_output(outputs)
    inventory = _ANSI.sub("", outputs.get("show inventory", "") or "")
    license_output = _ANSI.sub("", outputs.get("show license udi", "") or "")
    platform = _ANSI.sub("", "\n".join(value for cmd, value in outputs.items()
                                         if cmd.lower().strip() in ("show platform", "show platform | include (model|chassis|pid|serial)")
                                         and isinstance(value, str)))
    # Ein kurzer, schreibgeschützter Filter liefert den Hostnamen auch dann,
    # wenn ältere IOS-Versionen in `show version` keine Uptime-Zeile zeigen.
    running_hostname = _ANSI.sub("", outputs.get("show running-config | include ^hostname", "") or "")
    result: dict[str, str] = {}

    hostname = _first([
        r'^([A-Za-z0-9][A-Za-z0-9_.-]{0,79})\s+uptime\s+is\b',
        r'^([A-Za-z0-9][A-Za-z0-9_.-]{0,79})\s+up\s+for\b',
        r'^\s*hostname\s+([A-Za-z0-9][A-Za-z0-9_.-]{0,79})\s*$',
        r'^\s*Device\s+name\s*:\s*([A-Za-z0-9_.-]+)',
    ], f"{version}\n{running_hostname}", 80) or _prompt_hostname(prompt)
    if hostname.lower() in ("kernel", "system"):
        hostname = _prompt_hostname(prompt)
    if hostname and re.fullmatch(r"[A-Za-z0-9][A-Za-z0-9_.-]{0,79}", hostname):
        result['hostname'] = hostname

    firmware = _first(FIRMWARE_PATTERNS, version)
    if firmware:
        result['firmware'] = firmware

    pid, serial, description = _inventory_main_unit(inventory)
    udi_pid, udi_serial = _license_udi(license_output)
    # Manche ältere Cisco-Images liefern show inventory ohne NAME/DESCR,
    # aber mit eindeutigen Chassis-Feldern. Ausschließlich explizite Modell-
    # bzw. Seriennummern übernehmen, nie Modell aus dem Image-Namen raten.
    inventory_has_named_parts = bool(re.search(r'^\s*NAME\s*:', inventory, re.I | re.M))
    inventory_pid = "" if inventory_has_named_parts else _first([
        r'^\s*(?:PID|Product\s+ID|Model\s+(?:Number|Name))\s*:\s*([A-Za-z0-9][\w./-]+)',
    ], inventory)
    model = pid or _first(VERSION_MODEL_PATTERNS, version) or inventory_pid or udi_pid or _first(PLATFORM_MODEL_PATTERNS, platform)
    # IOS-Hardware-Ausgabe enthält nicht immer explizit "Model".
    if not model:
        model = _first(VERSION_FAMILY_MODEL_PATTERNS, version)
    if model:
        result['model'] = model

    serial = serial or _first_serial(VERSION_SERIAL_PATTERNS, version) or _first_serial(
        PLATFORM_SERIAL_PATTERNS, inventory if not inventory_has_named_parts else ""
    ) or udi_serial or _first_serial(PLATFORM_SERIAL_PATTERNS, platform)
    if serial and len(serial) >= 4:
        result['serial_number'] = serial

    uptime = _first(UPTIME_PATTERNS, "\n".join((version, outputs.get("show system uptime", "") or "")), 180)
    if uptime:
        result['uptime'] = uptime
    image = _first([
        r'^\s*System\s+image\s+file\s+is\s+["\']?([^"\'\r\n]+)',
        r'^\s*System\s+image\s*:\s*([^\r\n]+)',
        r'^\s*(?:system|nxos)\s+image\s+file\s*(?:is\s*)?:\s*["\']?([^"\'\r\n]+)',
    ], version, 250)
    if image:
        result['software_image'] = image

    for pattern, name in OS_PATTERNS:
        if re.search(pattern, version, re.I):
            result['os_family'] = name
            break

    result.update(parse_license(outputs))
    feature_set, _, _ = get_device_feature_set(0, version)
    # Cisco documents the 2960-X feature set as hardware-bound to the PID suffix.
    # This is not evidence of a separate license state/type or validity.
    switch_pid = re.fullmatch(r'WS-C2960X-[A-Z0-9]+-(L|LL)', model or '', re.I)
    if switch_pid:
        level = 'LAN Base' if switch_pid.group(1).upper() == 'L' else 'LAN Lite'
        feature_set = level + (' (' + feature_set.replace(' (', ' ').rstrip(')') + ')' if feature_set and feature_set.startswith('Universal') else ' (hardwaregebunden)')
    if feature_set:
        result['software_feature_set'] = feature_set

    category = _device_class(model, f'{description}\n{version}\n{platform}')
    if category:
        result['device_type'] = category
    return result


# Ablauf der Geräteprüfung
def run_commands(connection, device):
    """Prüft eine bestätigte EXEC-Sitzung und liefert das bestehende PHP-JSON."""
    runner = CommandRunner(connection)
    prompt = getattr(connection.connection, 'verified_login_prompt', '')
    if not isinstance(prompt, str) or cisco_prompt_mode(prompt) not in ('privileged', 'user'):
        try:
            prompt = connection.prompt()
        except Exception:
            prompt = str(getattr(connection.connection, 'base_prompt', '')) + '#'
    if cisco_prompt_mode(prompt) not in ('privileged', 'user'):
        prompt = ''
    runner.run(check_version)
    metadata = extract_device_metadata(runner.outputs, prompt)
    # Zeitkritische Metadaten vor den übrigen optionalen Hardwarebefehlen sichern.
    for key, check in [('hostname', get_device_hostname), ('uptime', get_device_uptime)]:
        if not metadata.get(key):
            value = runner.run(check)
            if value:
                metadata[key] = value
    runner.run(check_inventory)
    metadata.update(extract_device_metadata(runner.outputs, prompt))
    for key, check in [('model', get_device_model), ('serial_number', get_device_serial),
                       ('software_image', get_device_image), ('os_family', get_device_os), ('firmware', get_device_firmware)]:
        if not metadata.get(key):
            value = runner.run(check)
            if value:
                metadata[key] = value
    environment = runner.run(check_environment)
    env_output = runner.outputs.get(environment['evaluated_commands'][0], '') if environment else ''
    for check, component in [(check_fans, r'\bfan(?:s|tray|\d+)?\b'),
                             (check_power, r'\b(?:power|psu|ps\d+|sys\s+pwr)\b'),
                             (check_temperature, r'\b(?:temperature|temp|thermal)\b')]:
        # Eine erfolgreiche Sammelabfrage enthält nicht zwingend alle drei Zustände.
        if not re.search(component, env_output, re.I):
            runner.run(check)
    for check in CHECKS:
        runner.run(check)
    # Alte feste IOS-Images (3620 / frühes 2800-IOS) liefern das Feature Set;
    # moderne Lizenzabfragen sind bei eindeutig erkanntem Image nicht nötig.
    metadata.update(extract_device_metadata(runner.outputs, prompt))
    if not metadata.get('software_feature_set'):
        value = runner.run(get_device_feature_set)
        if value:
            metadata['software_feature_set'] = value
    fixed_legacy_image = bool(_classic_image_license(_version_output(runner.outputs)))
    license_fields = ('license_name', 'license_type', 'license_state', 'license_validity')
    target_licensed = bool(re.search(r'(?i)\b(?:CISCO2901(?:/K9)?|c2900-|WS-C2960X-|c2960x-)', metadata.get('model', '') + ' ' + _version_output(runner.outputs)))
    legacy_router = bool(re.search(r'(?i)\b(?:CISCO(?:2801|2811)(?:/K9)?\b|c2801-|c2800nm-)', metadata.get('model', '') + ' ' + _version_output(runner.outputs)))
    if legacy_router and not all(metadata.get(k) for k in license_fields):
        value = runner.run(get_legacy_license_features)
        if value:
            metadata.update(value)
    if not fixed_legacy_image and (target_licensed or not all(metadata.get(k) for k in license_fields)):
        value = runner.run(get_device_license)
        if value:
            metadata.update(value)
    if not metadata.get('model') or not metadata.get('device_type') or not metadata.get('serial_number'):
        value = runner.run(get_device_platform)
        if value:
            for key, item in value.items():
                metadata.setdefault(key, item)
    # Aus allen bestätigten CLI-Antworten nochmals die Geräteklasse bestimmen.
    metadata.update(extract_device_metadata(runner.outputs, prompt))
    return runner.result(metadata)
