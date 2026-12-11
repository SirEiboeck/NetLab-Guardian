"""Python-Ergebnis/ID-Weitergabe und Echo-tolerante Telnet-Vorbereitung prüfen."""
import sys
import types
import unittest
from pathlib import Path
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'python_scripts'))

# Für Offline-Unit-Tests Netmiko-Basis mocken; produktiv wird Netmiko==4.8.0 benutzt.
if 'netmiko' not in sys.modules:
    netmiko = types.ModuleType('netmiko')
    netmiko.ConnectHandler = lambda **kwargs: None
    ios_package = types.ModuleType('netmiko.cisco')
    ios = types.ModuleType('netmiko.cisco.cisco_ios')
    ios.CiscoIosTelnet = type('CiscoIosTelnet', (), {})
    exceptions = types.ModuleType('netmiko.exceptions')
    for name in ('NetmikoAuthenticationException', 'NetmikoTimeoutException', 'ReadTimeout'):
        setattr(exceptions, name, type(name, (Exception,), {}))
    sys.modules.update({
        'netmiko': netmiko, 'netmiko.cisco': ios_package,
        'netmiko.cisco.cisco_ios': ios, 'netmiko.exceptions': exceptions,
    })

import network_device
from commands import run_commands
from network_device import (AuditedCiscoIosTelnet, UnverifiedTelnetSession, cisco_prompt_mode,
                            bounded_read_command, PLATFORM_SUMMARY_COMMAND,
                            NetworkDevice, CliModeError, CliCommandTimeout, CliSessionUnusable,
                            NORMAL_COMMAND_TIMEOUT, PLATFORM_COMMAND_TIMEOUT)


class FakeConnection:
    def __init__(self, authentication_method):
        self.connection = types.SimpleNamespace(authentication_method=authentication_method)
        self.calls = []
        self.privileged = False

    def ensure_exec_mode(self):
        self.privileged = True

    def __enter__(self):
        return self

    def __exit__(self, *_):
        return False

    def command(self, cmd, timeout=None):
        self.calls.append(bounded_read_command(cmd))
        return {
            'show version': 'Cisco IOS Software, Version 15.2(4)\nRouter uptime is 5 hours',
            'show inventory': 'NAME: "Chassis", DESCR: "Cisco 2911"\nPID: CISCO2911/K9, VID: V02, SN: FCZ01234567',
            'show environment': 'Fan 1 Failed\nFan 2 OK',
            'show jasjoskj': "% Invalid input detected at '^' marker.",
        }.get(cmd, '% Invalid input detected at ^ marker.')

    def prompt(self):
        return 'Router#'


class CheckerTests(unittest.TestCase):
    def setUp(self):
        self.device = {
            'host': '10.78.2.9', 'device_type': 'cisco_ios_telnet',
            'commands': ['show jasjoskj', 'show environment'],
            'credentials': [{'id': 42, 'username': 'admin', 'password': 'secret'}],
            'enable_secrets': [],
        }

    def check_with_method(self, method):
        fake = FakeConnection(method)
        with patch.object(network_device, 'NetworkDevice', return_value=fake):
            result = NetworkDevice.check(self.device, run_commands)
        return fake, result

    def test_python_check_plan_is_independent_of_json_commands(self):
        base = {key: value for key, value in self.device.items() if key != 'commands'}
        clean = FakeConnection('no_login')
        legacy = FakeConnection('no_login')
        first = run_commands(clean, base)
        second = run_commands(legacy, {**base, 'commands': ['show arbitrary', 'show platform']})
        self.assertEqual(clean.calls, legacy.calls)
        self.assertEqual(first, second)
        self.assertNotIn('show arbitrary', legacy.calls)
        self.assertIn('show boot', clean.calls)
        self.assertIn('show platform software', clean.calls)

    def test_license_is_queried_and_returned_as_metadata(self):
        class LegacyLicense(FakeConnection):
            def command(self, cmd, timeout=None):
                if cmd == 'show license':
                    self.calls.append(cmd)
                    return '''Index 1 Feature: lanlite
                      Period left: 0 minute 0 second
                      Index 2 Feature: lanbase
                      Period left: Life time
                      License Type: Permanent
                      License State: Active, In Use'''
                return super().command(cmd)
        fake = LegacyLicense('no_login')
        with patch.object(network_device, 'NetworkDevice', return_value=fake):
            result = NetworkDevice.check(self.device, run_commands)
        self.assertEqual(fake.calls.count('show license'), 1)
        self.assertEqual(result['metadata']['license_name'], 'LAN Base')
        self.assertEqual(result['metadata']['license_type'], 'Permanent')
        entries = {item['command']: item for item in result['command_results']}
        self.assertEqual(entries['show license']['status'], 'success')
        self.assertTrue(entries['show license']['optional'])
        self.assertNotIn('show license summary', entries)

    def test_legacy_2801_feature_set_without_modern_license_queries(self):
        class Legacy2801(FakeConnection):
            def command(self, cmd, timeout=None):
                if cmd == 'show version':
                    self.calls.append(cmd)
                    return ('Cisco IOS Software, Version 12.4(9)T3\n'
                            'Router uptime is 1 day, 2 hours\n'
                            'System image file is "flash:c2801-adventerprisek9-mz.124-9.T3.bin"')
                return super().command(cmd, timeout)
        fake = Legacy2801('no_login')
        result = run_commands(fake, self.device)
        self.assertEqual(result['metadata']['software_feature_set'], 'Advanced Enterprise Services')
        self.assertEqual(result['metadata']['license_type'], 'Klassisches IOS-Image (imagebasiert)')
        self.assertEqual(result['metadata']['license_validity'], 'Nicht aus dem IOS-Image ermittelbar')
        self.assertNotIn('show license', fake.calls)
        self.assertNotIn('show license feature', fake.calls)

    def test_timed_out_full_version_recovered_by_filtered_version(self):
        class SlowVersion(FakeConnection):
            def command(self, cmd, timeout=None):
                if cmd == 'show version':
                    self.calls.append(cmd)
                    raise CliCommandTimeout('timeout')
                if cmd == 'show version | include Software':
                    self.calls.append(cmd)
                    return 'Cisco IOS Software, Version 12.4(9)T3'
                if cmd == 'show version | include uptime':
                    self.calls.append(cmd)
                    return 'Router uptime is 1 day, 2 hours'
                if cmd == 'show version | include image':
                    self.calls.append(cmd)
                    return 'System image file is "flash:c2801-adventerprisek9-mz.124-9.T3.bin"'
                return super().command(cmd, timeout)
        fake = SlowVersion('no_login')
        result = run_commands(fake, self.device)
        entries = {item['command']: item for item in result['command_results']}
        self.assertEqual(entries['show version']['status'], 'failed')
        self.assertTrue(entries['show version']['optional'])
        self.assertEqual(entries['show version | include Software']['status'], 'success')
        self.assertIn('show version', result['completed_commands'])
        self.assertNotIn('show version', result['evaluated_commands'])
        self.assertEqual(result['metadata']['software_feature_set'], 'Advanced Enterprise Services')
        self.assertEqual(len(result['issues']), 1)
        self.assertTrue(result['issues'][0]['code'].startswith('environment_health'))

    def test_version_uptime_fallback_if_software_filter_not_supported(self):
        class UptimeOnly(FakeConnection):
            def command(self, cmd, timeout=None):
                if cmd == 'show version':
                    self.calls.append(cmd)
                    raise CliCommandTimeout('timeout')
                if cmd == 'show version | include uptime':
                    self.calls.append(cmd)
                    return 'Router uptime is 5 hours'
                return super().command(cmd, timeout)
        fake = UptimeOnly('no_login')
        result = run_commands(fake, self.device)
        self.assertIn('show version', result['completed_commands'])
        self.assertNotIn('show version', result['evaluated_commands'])
        self.assertEqual(fake.calls.count('show version | include uptime'), 1)
        self.assertEqual(result['metadata']['uptime'], '5 hours')
        self.assertFalse(any(i['code'] == 'execution_failed' for i in result['issues']))

    def test_unknown_license_does_not_create_incident(self):
        fake, result = self.check_with_method('no_login')
        entries = {item['command']: item for item in result['command_results']}
        self.assertTrue(entries['show license']['optional'])
        self.assertEqual(entries['show license']['status'], 'unrecognised')
        self.assertNotIn('license_name', result['metadata'])
        self.assertFalse(any('license' in issue['code'] for issue in result['issues']))

    def test_password_only_creates_credential_id(self):
        _, result = self.check_with_method('vty_password_only')
        self.assertEqual(result['credential_id'], 42)
        self.assertTrue(result['authenticated'])
        self.assertEqual(result['status'], 'error')  # Fan 1 Failed bleibt ein echter Fehler
        states = {x['command']: x['status'] for x in result['command_results']}
        self.assertEqual(states['show version'], 'success')
        self.assertNotIn('show jasjoskj', states)
        self.assertIn('show boot', states)
        self.assertIn('show logging profile hardware-diagnostics', states)
        self.assertIn('show platform software', states)
        self.assertIn('show platform software status control-processor', states)
        self.assertEqual(states['show environment'], 'findings')
        self.assertNotIn('secret', str(result['command_results']))

    def test_prompt_is_preserved_when_later_prompt_read_fails(self):
        class LaterPromptBroken(FakeConnection):
            def __init__(self):
                super().__init__('no_login')
                self.reads = 0
            def prompt(self):
                self.reads += 1
                if self.reads > 1:
                    raise RuntimeError('prompt read unavailable after optional commands')
                return 'Switch#'
            def command(self, cmd, timeout=None):
                if cmd == 'show version':
                    self.calls.append(cmd)
                    return 'Cisco IOS Software, Version 15.2(2)E4'
                if cmd == 'show version | include uptime':
                    self.calls.append(cmd)
                    return ('Switch uptime is 7 hours\n'
                            'System image file is "flash:/c2960x-universalk9.bin"')
                return super().command(cmd)
        fake = LaterPromptBroken()
        with patch.object(network_device, 'NetworkDevice', return_value=fake):
            result = NetworkDevice.check(self.device, run_commands)
        self.assertEqual(result['metadata']['hostname'], 'Switch')
        self.assertEqual(result['metadata']['uptime'], '7 hours')
        self.assertEqual(result['metadata']['software_image'], 'flash:/c2960x-universalk9.bin')
        self.assertIn('show version | include uptime', fake.calls)

    def test_initial_verified_prompt_is_not_replaced_by_later_password_dialog(self):
        class LateDialog(FakeConnection):
            def __init__(self):
                super().__init__('no_login')
                self.reads = 0
            def prompt(self):
                self.reads += 1
                return 'Switch#' if self.reads == 1 else 'Password:'
            def command(self, cmd, timeout=None):
                if cmd == 'show version':
                    self.calls.append(cmd)
                    return 'Cisco IOS Software, Version 15.2(2)E4'
                return super().command(cmd)
        fake = LateDialog()
        with patch.object(network_device, 'NetworkDevice', return_value=fake):
            result = NetworkDevice.check(self.device, run_commands)
        self.assertEqual(result['metadata']['hostname'], 'Switch')

    def test_base_prompt_fallback_if_initial_prompt_read_fails(self):
        class BasePrompt(FakeConnection):
            def __init__(self):
                super().__init__('no_login')
                self.connection.base_prompt = 'LAB-SW'
            def prompt(self):
                raise RuntimeError('prompt read unavailable')
            def command(self, cmd, timeout=None):
                if cmd == 'show version':
                    self.calls.append(cmd)
                    return 'Cisco IOS Software, Version 15.2(2)E4'
                return super().command(cmd)
        fake = BasePrompt()
        with patch.object(network_device, 'NetworkDevice', return_value=fake):
            result = NetworkDevice.check(self.device, run_commands)
        self.assertEqual(result['metadata']['hostname'], 'LAB-SW')

    def test_early_uptime_and_verified_login_prompt_survive_later_command_timeout(self):
        class LegacyTelnet(FakeConnection):
            def __init__(self):
                super().__init__('no_login')
                # Telnet hat den Prompt beim Login bestätigt, aber spätere
                # find_prompt()-Abfragen liefern bei diesem Image nichts mehr.
                self.connection.verified_login_prompt = 'Switch#'
                self.connection.base_prompt = ''
            def prompt(self):
                raise RuntimeError('prompt read after login failed')
            def command(self, cmd, timeout=None):
                self.calls.append(cmd)
                if cmd == 'show version':
                    return ('Cisco IOS Software, Version 15.2(2)E4\n'
                            'System image file is "flash:/c2960x-universalk9.bin"')
                if cmd == 'show version | include uptime':
                    return 'Switch uptime is 9 hours, 43 minutes'
                if cmd == 'show environment':
                    raise CliCommandTimeout('optional command took too long')
                if cmd == 'show inventory':
                    return 'NAME: "1", DESCR: "Switch"\nPID: WS-C2960X-24PS-L, SN: FOC12345678'
                return '% Invalid input detected at ^ marker.'
        self.device['commands'] = ['show environment']
        fake = LegacyTelnet()
        with patch.object(network_device, 'NetworkDevice', return_value=fake):
            result = NetworkDevice.check(self.device, run_commands)
        self.assertEqual(result['metadata']['hostname'], 'Switch')
        self.assertEqual(result['metadata']['uptime'], '9 hours, 43 minutes')
        self.assertEqual(result['metadata']['software_image'], 'flash:/c2960x-universalk9.bin')
        self.assertLess(fake.calls.index('show version | include uptime'),
                        fake.calls.index('show environment'))

    def test_no_uptime_fallback_if_show_version_already_contains_uptime(self):
        fake, result = self.check_with_method('no_login')
        self.assertEqual(result['metadata']['uptime'], '5 hours')
        self.assertNotIn('show version | include uptime', fake.calls)

    def test_no_login_has_no_credential_assignment(self):
        _, result = self.check_with_method('no_login')
        self.assertNotIn('credential_id', result)
        self.assertTrue(result['cli_accessible'])
        self.assertFalse(result['authenticated'])

    def test_actual_enable_secret_index_is_reported_without_password(self):
        fake = FakeConnection('username_password')
        fake.used_enable_secret_index = 1
        self.device['enable_secrets'] = ['wrong', 'correct_enable']
        with patch.object(network_device, 'NetworkDevice', return_value=fake):
            result = NetworkDevice.check(self.device, run_commands)
        self.assertEqual(result.get('enable_secret_index'), 1)
        self.assertNotIn('correct_enable', str(result['command_results']))

    def test_optional_ios_syntax_fallback_keeps_hardware_findings(self):
        class LegacyIos(FakeConnection):
            def command(self, cmd, timeout=None):
                self.calls.append(cmd)
                if cmd in ('show environment', 'show environment all'):
                    return "% Invalid input detected at '^' marker."
                if cmd == 'show env all':
                    return 'Fan 1 Failed\nFan 2 OK'
                return super().command(cmd)
        fake = LegacyIos('vty_password_only')
        self.device['commands'] = ['show environment']
        with patch.object(network_device, 'NetworkDevice', return_value=fake):
            result = NetworkDevice.check(self.device, run_commands)
        states = {c['command']: c['status'] for c in result['command_results']}
        self.assertEqual(states['show environment'], 'unrecognised')
        self.assertEqual(states['show env all'], 'findings')
        self.assertEqual(sum(x['code'].startswith('environment_health') for x in result['issues']), 1)
        self.assertEqual(fake.calls.count('show environment'), 1)

    def test_nxos_falls_back_to_subsystem_checks(self):
        class Nexus(FakeConnection):
            def command(self, cmd, timeout=None):
                if cmd == 'show version':
                    return 'Cisco Nexus Operating System (NX-OS) Software\nNXOS: version 9.3(5)'
                if cmd in ('show environment', 'show environment all', 'show env all'):
                    return "% Invalid input detected at '^' marker."
                if cmd == 'show environment fan':
                    return 'Fan 1 Failed\nFan 2 OK'
                if cmd in ('show environment power', 'show environment temperature'):
                    return 'All normal'
                return super().command(cmd)
        self.device['commands'] = ['show version']
        fake = Nexus('ssh')
        with patch.object(network_device, 'NetworkDevice', return_value=fake):
            result = NetworkDevice.check(self.device, run_commands)
        states = {c['command']: c['status'] for c in result['command_results']}
        self.assertEqual(states['show environment fan'], 'findings')
        self.assertIn('show environment power', states)
        self.assertIn('show environment temperature', states)
        self.assertEqual(len([x for x in result['issues'] if x['code'].startswith('environment_health')]), 1)




    def test_optional_command_exception_is_not_a_device_incident(self):
        class WithMissingCommand(FakeConnection):
            def command(self, cmd, timeout=None):
                if cmd == 'show inventory':
                    return '% Invalid input detected'
                if cmd == 'show platform':
                    raise RuntimeError('Older IOS did not respond')
                return super().command(cmd)
        self.device['commands'] = ['show platform']
        with patch.object(network_device, 'NetworkDevice', return_value=WithMissingCommand('ssh')):
            result = NetworkDevice.check(self.device, run_commands)
        states = {c['command']: c['status'] for c in result['command_results']}
        self.assertEqual(states[PLATFORM_SUMMARY_COMMAND], 'failed')
        self.assertFalse(any(x['code'] == 'execution_failed' for x in result['issues']))


    def test_command_waits_for_complete_prompt_not_hostname_inside_output(self):
        import re
        for hostname in ('Switch', 'Router', 'Lab-SW.1'):
            with self.subTest(hostname=hostname):
                class StreamingConnection:
                    verified_login_prompt = hostname + '>'
                    def send_command(self, cmd, **kwargs):
                        expect = kwargs['expect_string']
                        # Simulate the accumulation used by Netmiko. The old
                        # base_prompt expression would stop at the echo or uptime.
                        partial = f'{hostname}#show version\nCisco IOS Software, Version 15.2(2)E4\n{hostname} uptime is 5 hours'
                        self.assert_not_prompt = not re.search(expect, partial)
                        self.assert_not_config = not re.search(expect, f'{hostname}(config)#')
                        full = partial + f'\nProcessor board ID FOC12345678\n{hostname}#'
                        if not re.search(expect, full):
                            raise AssertionError('Full EXEC prompt not recognized')
                        return full
                net = NetworkDevice.__new__(NetworkDevice)
                net.connection = StreamingConnection()
                net._enable_succeeded = True
                net._cli_desynced = False
                output = net.command('show version')
                self.assertTrue(net.connection.assert_not_prompt)
                self.assertTrue(net.connection.assert_not_config)
                self.assertIn('uptime is 5 hours', output)
                self.assertIn('Processor board ID FOC12345678', output)
                self.assertFalse(output.endswith(hostname + '#'))

    def test_enter_privileged_mode_before_any_show_and_without_password(self):
        class OpenEnable:
            secret = None
            def __init__(self):
                self.privileged = False
                self.sent = []
            def check_enable_mode(self):
                return self.privileged
            def enable(self):
                self.privileged = True
                return 'Router#'  # Kein Passwort-Prompt
            verified_login_prompt = 'Router#'
            def send_command(self, cmd, **kwargs):
                if not self.privileged:
                    raise AssertionError('Show-Befehl wurde im > Modus gesendet')
                self.sent.append((cmd, kwargs))
                return 'Cisco IOS Software, Version 15.2(4)'
        net = NetworkDevice.__new__(NetworkDevice)
        net.connection = OpenEnable()
        net._enable_attempted = net._enable_succeeded = net._cli_desynced = False
        net.used_enable_secret_index = None
        net.enable_secrets = []
        self.assertIn('Cisco IOS', net.command('show version'))
        self.assertEqual(net.connection.sent[0][0], 'show version')
        self.assertTrue(net._enable_succeeded)
        self.assertIsNone(net.used_enable_secret_index)

    def test_real_enable_password_is_assigned_only_if_prompt_was_seen(self):
        class ProtectedEnable:
            secret = ''
            def __init__(self, no_password=False):
                self.privileged = False
                self.no_password = no_password
            def check_enable_mode(self):
                return self.privileged
            def enable(self):
                if self.secret != 'correct' and not self.no_password:
                    raise ValueError('Incorrect password')
                self.privileged = True
                return 'Password: \nRouter#' if not self.no_password else 'Router#'
        net = NetworkDevice.__new__(NetworkDevice)
        net.connection = ProtectedEnable()
        net._enable_attempted = net._enable_succeeded = net._cli_desynced = False
        net.used_enable_secret_index = None
        net.enable_secrets = ['correct']
        net.ensure_exec_mode()
        self.assertEqual(net.used_enable_secret_index, 0)

        net.connection = ProtectedEnable(no_password=True)
        net._enable_attempted = net._enable_succeeded = net._cli_desynced = False
        net.used_enable_secret_index = None
        net.ensure_exec_mode()
        self.assertIsNone(net.used_enable_secret_index)

    def test_all_show_commands_refused_if_enable_unavailable(self):
        class MissingEnable:
            secret = None
            def check_enable_mode(self):
                return False
            def enable(self):
                raise ValueError('Requires enable secret')
            verified_login_prompt = 'Router#'
            def send_command(self, cmd, **kwargs):
                raise AssertionError('Never send a show command at >')
            def disconnect(self):
                pass
        net = NetworkDevice.__new__(NetworkDevice)
        net.connection = MissingEnable()
        net._enable_attempted = net._enable_succeeded = net._cli_desynced = False
        net.used_enable_secret_index = None
        net.enable_secrets = []
        with self.assertRaises(CliModeError):
            net.command('show version')
        self.assertIsNone(net.connection)

    def test_longer_timeout_and_one_fresh_session_after_timeout(self):
        from netmiko.exceptions import ReadTimeout

        class SlowConnection:
            def __init__(self):
                self.commands = []
                self.disconnected = False
            verified_login_prompt = 'Router#'
            def send_command(self, cmd, **kwargs):
                self.commands.append((cmd, kwargs))
                raise ReadTimeout('Read timeout')
            def disconnect(self):
                self.disconnected = True

        class FreshConnection:
            secret = ''
            def __init__(self):
                self.commands = []
                self.enabled = False
            def check_enable_mode(self):
                return self.enabled
            def enable(self):
                self.enabled = True
                return 'Router#'
            verified_login_prompt = 'Router#'
            def send_command(self, cmd, **kwargs):
                if not self.enabled:
                    raise AssertionError('CLI nur mit #')
                self.commands.append((cmd, kwargs))
                return 'Fan 1 OK'
            def disconnect(self):
                pass

        slow, fresh = SlowConnection(), FreshConnection()
        net = NetworkDevice.__new__(NetworkDevice)
        net.connection = slow
        net._enable_attempted = False
        net._enable_succeeded = True
        net._cli_desynced = False
        net._timeout_reconnects = 0
        net.used_enable_secret_index = None
        net.enable_secrets = []
        with patch.object(net, '_open', side_effect=lambda: setattr(net, 'connection', fresh)) as opening:
            with self.assertRaises(CliCommandTimeout):
                net.command('show inventory')
            self.assertEqual(slow.commands[0][1]['read_timeout'], NORMAL_COMMAND_TIMEOUT)
            # Kein zweites "show inventory" in der noch laufenden Sitzung.
            self.assertEqual(net.command('show environment'), 'Fan 1 OK')
            opening.assert_called_once()
        self.assertTrue(slow.disconnected)
        self.assertEqual([cmd for cmd, _ in slow.commands], ['show inventory'])
        self.assertEqual([cmd for cmd, _ in fresh.commands], ['show environment'])
        self.assertTrue(fresh.enabled)
        self.assertEqual(net._timeout_reconnects, 1)

    def test_second_timeout_blocks_later_commands_without_sending(self):
        from netmiko.exceptions import ReadTimeout
        class StillSlow:
            def __init__(self): self.commands = []
            def check_enable_mode(self): return True
            verified_login_prompt = 'Router#'
            def send_command(self, cmd, **kwargs):
                self.commands.append((cmd, kwargs))
                raise ReadTimeout('Read timeout')
            def disconnect(self): pass
        old, fresh = StillSlow(), StillSlow()
        net = NetworkDevice.__new__(NetworkDevice)
        net.connection = old
        net._enable_attempted = False
        net._enable_succeeded = True
        net._cli_desynced = False
        net._timeout_reconnects = 0
        net.used_enable_secret_index = None
        net.enable_secrets = []
        with patch.object(net, '_open', side_effect=lambda: setattr(net, 'connection', fresh)) as opening:
            with self.assertRaises(CliCommandTimeout):
                net.command('show inventory')
            with self.assertRaises(CliCommandTimeout):
                net.command('show environment')
            with self.assertRaises(CliSessionUnusable):
                net.command('show env all')
            opening.assert_called_once()
        self.assertEqual([c for c, _ in old.commands], ['show inventory'])
        self.assertEqual([c for c, _ in fresh.commands], ['show environment'])

    def test_filtered_platform_has_independent_timeout_and_not_repeated(self):
        from netmiko.exceptions import ReadTimeout
        class SlowPlatform:
            def __init__(self): self.commands = []
            verified_login_prompt = 'Router#'
            def send_command(self, cmd, **kwargs):
                self.commands.append((cmd, kwargs))
                raise ReadTimeout('Read timeout')
            def disconnect(self): pass
        net = NetworkDevice.__new__(NetworkDevice)
        net.connection = SlowPlatform()
        net._enable_attempted = False
        net._enable_succeeded = True
        net._cli_desynced = False
        net._timeout_reconnects = 0
        with self.assertRaises(CliCommandTimeout):
            net.command('show platform')
        self.assertEqual(net.connection.commands[0][0], PLATFORM_SUMMARY_COMMAND)
        self.assertEqual(net.connection.commands[0][1]['read_timeout'], PLATFORM_COMMAND_TIMEOUT)
        self.assertEqual(len(net.connection.commands), 1)

    def test_command_log_distinguishes_timeout_from_unsent_followups(self):
        class TimedOutAfterVersion(FakeConnection):
            def command(self, cmd, timeout=None):
                self.calls.append(bounded_read_command(cmd))
                if cmd == 'show inventory':
                    raise CliCommandTimeout('Cisco-Prompt nicht erkannt')
                if cmd.startswith('show environment') or cmd == 'show env all':
                    raise CliSessionUnusable('Nach zweitem Timeout kein Zugriff')
                if cmd == 'show version':
                    return 'Cisco IOS Software, Version 15.2(4)'
                return '% Invalid input detected'
        self.device['commands'] = ['show version']
        fake = TimedOutAfterVersion('ssh')
        with patch.object(network_device, 'NetworkDevice', return_value=fake):
            result = NetworkDevice.check(self.device, run_commands)
        details = {entry['command']: entry['detail'] for entry in result['command_results']}
        self.assertIn('Zeitlimit überschritten', details['show inventory'])
        self.assertIn('nicht gesendet', details['show environment'])
        self.assertNotIn('secret', str(result['command_results']))

    def test_scanner_defers_platform_and_logs_real_filtered_command(self):
        class GoodPlatform(FakeConnection):
            def command(self, cmd, timeout=None):
                if cmd == 'show inventory':
                    return '% Invalid input detected'
                if cmd == 'show platform':
                    self.calls.append(bounded_read_command(cmd))
                    return 'Chassis: CISCO2911\nModel: CISCO2911'
                return super().command(cmd)
        self.device['commands'] = ['show platform', 'show environment']
        fake = GoodPlatform('ssh')
        with patch.object(network_device, 'NetworkDevice', return_value=fake):
            result = NetworkDevice.check(self.device, run_commands)
        self.assertTrue(fake.privileged)
        self.assertIn(PLATFORM_SUMMARY_COMMAND, fake.calls)
        self.assertNotIn('show platform', fake.calls)
        self.assertLess(fake.calls.index('show environment'), fake.calls.index(PLATFORM_SUMMARY_COMMAND))
        states = {c['command']: c['status'] for c in result['command_results']}
        self.assertEqual(states[PLATFORM_SUMMARY_COMMAND], 'success')

    def test_version_pipe_fallback_only_for_missing_metadata(self):
        """Fehlende Informationen gezielt nachladen, Boot separat prüfen."""
        class LegacyVersion(FakeConnection):
            def command(self, cmd, timeout=None):
                if cmd == 'show version':
                    self.calls.append(cmd)
                    return 'Cisco IOS Software, Version 15.2(4)'
                if cmd == 'show version | include uptime':
                    self.calls.append(cmd)
                    return 'LAB-RTR uptime is 5 hours, 30 minutes'
                if cmd == 'show version | include image':
                    self.calls.append(cmd)
                    return 'System image file is "flash0:c2900-running.bin"'
                if cmd == 'show environment':
                    self.calls.append(cmd)
                    return 'Fan 1 OK'
                return super().command(cmd)
        self.device['commands'] = ['show version']
        fake = LegacyVersion('ssh')
        with patch.object(network_device, 'NetworkDevice', return_value=fake):
            result = NetworkDevice.check(self.device, run_commands)
        self.assertEqual(result['metadata']['uptime'], '5 hours, 30 minutes')
        self.assertEqual(result['metadata']['software_image'], 'flash0:c2900-running.bin')
        self.assertEqual(result['metadata']['device_type'], 'Router')
        self.assertIn('show version | include uptime', fake.calls)
        self.assertIn('show version | include image', fake.calls)
        self.assertIn('show boot', fake.calls)
        self.assertEqual(fake.calls.count('show version'), 1)


    def test_scanner_skips_every_show_when_enable_fails(self):
        class NotPrivileged(FakeConnection):
            def ensure_exec_mode(self):
                raise CliModeError('enable secret fehlt')
            def command(self, cmd, timeout=None):
                self.fail_if_called()
        fake = NotPrivileged('ssh')
        with patch.object(network_device, 'NetworkDevice', return_value=fake):
            result = NetworkDevice.check(self.device, run_commands)
        self.assertEqual(result['issues'][0]['code'], 'enable_secret_rejected')
        self.assertTrue(result['login_succeeded'])
        self.assertFalse(result['cli_accessible'])
        self.assertEqual(fake.calls, [])

    def test_next_login_is_tested_if_previous_login_lacked_enable(self):
        attempted_logins = []
        class LoginWithOptionalEnable(FakeConnection):
            def __init__(self, authentication_method, username):
                super().__init__(authentication_method)
                self.username = username
            def ensure_exec_mode(self):
                if self.username == 'limited':
                    raise CliModeError('enable secret fehlt')
                self.privileged = True
        def connect(**kwargs):
            attempted_logins.append(kwargs['username'])
            return LoginWithOptionalEnable('username_password', kwargs['username'])
        self.device['credentials'] = [
            {'id': 42, 'username': 'limited', 'password': 'valid'},
            {'id': 43, 'username': 'privileged', 'password': 'valid'},
        ]
        with patch.object(network_device, 'NetworkDevice', side_effect=connect):
            result = NetworkDevice.check(self.device, run_commands)
        self.assertEqual(attempted_logins, ['limited', 'privileged'])
        self.assertEqual(result.get('credential_id'), 43)
        self.assertNotEqual(result.get('output'), 'Login erfolgreich; Privileged-EXEC (#) nicht erreichbar')

    def test_first_credential_timeout_does_not_skip_other_logins(self):
        from netmiko.exceptions import NetmikoTimeoutException
        attempted_logins = []
        def connect(**kwargs):
            attempted_logins.append(kwargs['username'])
            if kwargs['username'] == 'slow':
                raise NetmikoTimeoutException('Telnet banner timed out')
            return FakeConnection('username_password')
        self.device['credentials'] = [
            {'id': 42, 'username': 'slow', 'password': ''},
            {'id': 43, 'username': 'works', 'password': 'valid'},
        ]
        with patch.object(network_device, 'NetworkDevice', side_effect=connect):
            result = NetworkDevice.check(self.device, run_commands)
        self.assertEqual(attempted_logins, ['slow', 'works'])
        self.assertEqual(result.get('credential_id'), 43)
        self.assertNotEqual(result.get('status'), 'unreachable')

    def test_login_without_enable_takes_priority_over_rejected_password(self):
        from netmiko.exceptions import NetmikoAuthenticationException
        def connect(**kwargs):
            if kwargs['username'] == 'wrong':
                raise NetmikoAuthenticationException('Rejected')
            return LoginWithoutEnable('username_password')
        class LoginWithoutEnable(FakeConnection):
            def ensure_exec_mode(self):
                raise CliModeError('not privileged')
        self.device['credentials'] = [
            {'id': 42, 'username': 'working', 'password': 'valid'},
            {'id': 43, 'username': 'wrong', 'password': 'invalid'},
        ]
        with patch.object(network_device, 'NetworkDevice', side_effect=connect):
            result = NetworkDevice.check(self.device, run_commands)
        self.assertEqual(result['issues'][0]['code'], 'enable_secret_rejected')
        self.assertTrue(result['login_succeeded'])

    def test_confirmed_login_is_not_reported_as_bad_password_if_enable_fails(self):
        class LoginWithoutEnable(FakeConnection):
            def ensure_exec_mode(self):
                raise CliModeError('enable failed')
        self.device['credentials'] = [
            {'id': 42, 'username': 'limited', 'password': 'correct'},
        ]
        with patch.object(network_device, 'NetworkDevice', return_value=LoginWithoutEnable('username_password')):
            result = NetworkDevice.check(self.device, run_commands)
        self.assertEqual(result['status'], 'error')
        self.assertEqual(result['issues'][0]['code'], 'enable_secret_rejected')
        self.assertTrue(result['login_succeeded'])
        self.assertTrue(result['authenticated'])
        self.assertFalse(result['cli_accessible'])
        self.assertNotIn('credential_id', result)

    def test_cisco_prompt_modes_are_not_confused(self):
        self.assertEqual(cisco_prompt_mode('Router#'), 'privileged')
        self.assertEqual(cisco_prompt_mode('Router>'), 'user')
        self.assertEqual(cisco_prompt_mode('Router(config)#'), 'config')
        self.assertEqual(cisco_prompt_mode('Router(config-if)#'), 'config')
        self.assertEqual(cisco_prompt_mode('Router(config-router-af)#'), 'config')
        self.assertEqual(cisco_prompt_mode('Password:'), 'unknown')
        self.assertEqual(cisco_prompt_mode('rommon 1 >'), 'unknown')
        self.assertEqual(cisco_prompt_mode('Router(other)#'), 'unknown')

    def test_config_interface_prompt_returns_to_exec_before_show(self):
        connection = AuditedCiscoIosTelnet()
        state = ['Router(config-if)#']
        commands = []
        connection.find_prompt = lambda: state[0]
        def timing(command, **_):
            commands.append(command)
            if command == 'end':
                state[0] = 'Router#'
            return state[0]
        connection.send_command_timing = timing
        connection.session_preparation()
        self.assertEqual(connection.verified_login_prompt, 'Router#')
        self.assertEqual(connection.base_prompt, 'Router')
        self.assertEqual(commands, ['end', 'terminal length 0'])

        # Auch eine neu geprüfte Sitzung darf config# nicht als gültiges
        # Enable-# zählen; vor den Show-Befehlen ist end erforderlich.
        state[0] = 'Router(config-vlan)#'
        net = NetworkDevice.__new__(NetworkDevice)
        net.connection = connection
        net._enable_attempted = net._enable_succeeded = net._cli_desynced = False
        net.used_enable_secret_index = None
        net.enable_secrets = []
        net.ensure_exec_mode()
        self.assertTrue(net._enable_succeeded)
        self.assertEqual(commands.count('end'), 2)

    def test_direct_exec_prompt_does_not_send_enable_or_credentials(self):
        connection = AuditedCiscoIosTelnet()
        connection.find_prompt = lambda: 'Switch#'
        commands = []
        connection.send_command_timing = lambda cmd, **kwargs: commands.append(cmd) or ''
        connection.session_preparation()
        self.assertEqual(commands, ['terminal length 0'])
        net = NetworkDevice.__new__(NetworkDevice)
        net.connection = connection
        net._enable_attempted = net._enable_succeeded = net._cli_desynced = False
        net.used_enable_secret_index = None
        net.enable_secrets = []
        net.ensure_exec_mode()
        self.assertTrue(net._enable_succeeded)
        self.assertFalse(net._enable_attempted)
        self.assertEqual(commands, ['terminal length 0'])

    def test_direct_exec_keeps_one_open_vty_and_no_fake_credential_verification(self):
        # Ein offener #-Prompt ist kein Nachweis gespeicherter Credentials.
        # Keine zweite Sitzung erzeugen; konkurrierendes PuTTY kann VTY belegen.
        class FakeTelnet:
            RETURN = "\n"
            def __init__(self, authentication_method):
                self.authentication_method = authentication_method
                self.remote_conn = types.SimpleNamespace(close=self.close)
                self.writes = []
                self.closed = False
            def verified_exec_prompt(self):
                return 'Switch#'
            def write_channel(self, command):
                self.writes.append(command)
            def close(self):
                self.closed = True
            def disconnect(self):
                raise AssertionError('Kein zweiter exit durch disconnect!')

        existing = FakeTelnet('no_login')
        fresh = FakeTelnet('username_password')
        net = NetworkDevice.__new__(NetworkDevice)
        net._device_type = 'cisco_ios_telnet'
        net._params = {'host': '10.78.1.4', 'username': 'admin', 'password': 'secret'}
        net.connection = None
        with patch('network_device.AuditedCiscoIosTelnet', side_effect=[existing, fresh]) as opening:
            net._open()
        opening.assert_called_once()
        self.assertEqual(existing.writes, [])
        self.assertFalse(existing.closed)
        self.assertIs(net.connection, existing)
        self.assertEqual(net.connection.authentication_method, 'no_login')
        self.assertFalse(fresh.closed)

    def test_no_login_stays_unverified_without_extra_connection(self):
        class FakeTelnet:
            RETURN = '\r'
            def __init__(self):
                self.authentication_method = 'no_login'
                self.writes = []
                self.remote_conn = types.SimpleNamespace(close=lambda: None)
            def verified_exec_prompt(self):
                return 'Switch>'
            def write_channel(self, cmd):
                self.writes.append(cmd)

        old, fresh = FakeTelnet(), FakeTelnet()
        net = NetworkDevice.__new__(NetworkDevice)
        net._device_type = 'cisco_ios_telnet'
        net._params = {'host': '10.78.1.4', 'username': 'admin', 'password': 'secret'}
        net.connection = None
        with patch('network_device.AuditedCiscoIosTelnet', side_effect=[old, fresh]) as opening:
            net._open()
        opening.assert_called_once()
        self.assertEqual(old.writes, [])
        self.assertEqual(fresh.writes, [])
        self.assertIs(net.connection, old)
        self.assertEqual(net.connection.authentication_method, 'no_login')

    def test_password_prompt_does_not_trigger_logout_or_extra_connection(self):
        class Authenticated:
            authentication_method = 'vty_password_only'
            def verified_exec_prompt(self):
                raise AssertionError('Nicht unnötig prüfen')
            def write_channel(self, cmd):
                raise AssertionError('exit trotz Passwortanmeldung')
        connection = Authenticated()
        net = NetworkDevice.__new__(NetworkDevice)
        net._device_type = 'cisco_ios_telnet'
        net._params = {'host': '10.78.1.4', 'username': '', 'password': 'secret'}
        net.connection = None
        with patch('network_device.AuditedCiscoIosTelnet', return_value=connection) as opening:
            net._open()
        opening.assert_called_once()
        self.assertIs(net.connection, connection)

    def test_unknown_prompt_cannot_receive_exit(self):
        class Unknown:
            RETURN = '\r'
            remote_conn = types.SimpleNamespace(close=lambda: None)
            def verified_exec_prompt(self):
                return 'Password:'
            def write_channel(self, cmd):
                raise AssertionError('Nicht in Passwortdialog schreiben')
        with self.assertRaises(UnverifiedTelnetSession):
            NetworkDevice._logout_open_telnet_session(Unknown())

    def test_no_unnecessary_relogin_when_second_connection_would_fail(self):
        from netmiko.exceptions import NetmikoAuthenticationException
        class Old:
            RETURN = '\r'
            authentication_method = 'no_login'
            def __init__(self):
                self.remote_conn = types.SimpleNamespace(close=lambda: None)
                self.writes = []
            def verified_exec_prompt(self):
                return 'Switch#'
            def write_channel(self, cmd):
                self.writes.append(cmd)
        old = Old()
        net = NetworkDevice.__new__(NetworkDevice)
        net._device_type = 'cisco_ios_telnet'
        net._params = {'host': '10.78.1.4', 'username': 'admin', 'password': 'wrong'}
        net.connection = None
        with patch('network_device.AuditedCiscoIosTelnet', side_effect=[old, NetmikoAuthenticationException('Rejected')]) as opening:
            net._open()
        opening.assert_called_once()
        self.assertIs(net.connection, old)
        self.assertEqual(old.writes, [])

    def test_explicit_vty_busy_stops_credential_retries(self):
        from network_device import TelnetVtyBusy
        self.device['credentials'] = [{'id': 42, 'username': 'admin', 'password': 'secret'}]
        with patch.object(network_device, 'NetworkDevice', side_effect=TelnetVtyBusy('all lines busy')) as connecting:
            result = NetworkDevice.check(self.device, run_commands)
        connecting.assert_called_once()
        self.assertEqual(result['issues'][0]['code'], 'telnet_vty_busy')
        self.assertFalse(result['authenticated'])

    def test_vty_busy_banner_does_not_send_credentials_or_enter(self):
        from netmiko.cisco.cisco_ios import CiscoIosTelnet
        from network_device import TelnetVtyBusy
        connection = AuditedCiscoIosTelnet()
        with (patch.object(CiscoIosTelnet, 'read_channel', return_value='All lines are busy', create=True),
              patch.object(CiscoIosTelnet, 'write_channel', side_effect=AssertionError('unexpected write'), create=True),
              patch.object(CiscoIosTelnet, 'telnet_login', side_effect=AssertionError('unexpected login'), create=True)):
            with self.assertRaises(TelnetVtyBusy):
                connection.telnet_login()

    def test_telnet_timeout_is_not_reported_as_bad_password(self):
        from netmiko.exceptions import NetmikoTimeoutException
        self.device['credentials'] = [{'id': 42, 'username': 'admin', 'password': 'secret'}]
        with patch.object(network_device, 'NetworkDevice', side_effect=NetmikoTimeoutException('banner timeout')):
            result = NetworkDevice.check(self.device, run_commands)
        self.assertEqual(result['issues'][0]['code'], 'telnet_no_response')
        self.assertFalse(result['authenticated'])

    def test_partial_legacy_version_uses_filtered_hardware_fallbacks(self):
        class LegacyLimited(FakeConnection):
            def command(self, cmd, timeout=None):
                if cmd == 'show inventory':
                    self.calls.append(cmd)
                    return "% Invalid input detected at '^' marker."
                if cmd == 'show version | include Model':
                    self.calls.append(cmd)
                    return 'Switch Ports Model SW Version SW Image\n* 1 24 WS-C2960-24TT-L 15.2(2)E4 C2960-LANBASEK9-M'
                if cmd == 'show version | include Processor':
                    self.calls.append(cmd)
                    return 'Processor board ID FOC1234ABCD'
                if cmd == 'show version | include image':
                    self.calls.append(cmd)
                    return 'System image file is "flash:c2960-lanbasek9.bin"'
                return super().command(cmd)
        fake = LegacyLimited('no_login')
        with patch.object(network_device, 'NetworkDevice', return_value=fake):
            result = NetworkDevice.check(self.device, run_commands)
        self.assertEqual(result['metadata']['device_type'], 'Switch')
        self.assertEqual(result['metadata']['model'], 'WS-C2960-24TT-L')
        self.assertEqual(result['metadata']['serial_number'], 'FOC1234ABCD')
        self.assertEqual(result['metadata']['software_image'], 'flash:c2960-lanbasek9.bin')
        self.assertIn('show version | include Model', fake.calls)
        self.assertIn('show version | include Processor', fake.calls)

    def test_passwordless_telnet_fallback_even_with_saved_credentials(self):
        from netmiko.exceptions import NetmikoAuthenticationException
        attempts = []
        def login(**kwargs):
            attempts.append((kwargs['username'], kwargs['password']))
            if kwargs['password']:
                raise NetmikoAuthenticationException('Rejected')
            return FakeConnection('no_login')
        self.device['credentials'] = [{'id': 42, 'username': 'admin', 'password': 'wrong'}]
        with patch.object(network_device, 'NetworkDevice', side_effect=login):
            result = NetworkDevice.check(self.device, run_commands)
        self.assertEqual(attempts, [('admin', 'wrong'), ('', '')])
        self.assertTrue(result['cli_accessible'])
        self.assertFalse(result['authenticated'])
        self.assertNotIn('credential_id', result)

    def test_optional_fallbacks_marked_for_display_filter(self):
        _, result = self.check_with_method('no_login')
        entries = {item['command']: item for item in result['command_results']}
        self.assertTrue(entries['show boot']['optional'])
        self.assertNotIn('show jasjoskj', entries)
        self.assertTrue(entries['show inventory']['optional'])
        self.assertTrue(any(x.get('optional') for x in result['command_results']))

    def test_netmiko_preparation_does_not_require_echo(self):
        connection = AuditedCiscoIosTelnet()
        connection.find_prompt = lambda: 'Router>'
        calls = []
        connection.send_command_timing = lambda *a, **k: calls.append((a, k)) or ''
        connection.session_preparation()
        self.assertEqual(connection.base_prompt, 'Router')
        self.assertEqual(calls[0][0], ('terminal length 0',))
        self.assertEqual(calls[0][1]['cmd_verify'], False)
        self.assertNotIn('terminal width 511', str(calls))

    def test_netmiko_telnet_is_allowed_to_repeat_legitimate_prompt_writes(self):
        # Ein älteres IOS kann Username/Password-Prompts wiederholen. In
        # früheren Versionen hat der eigene write_channel-Hook nach dem
        # zweiten Write NetmikoAuthenticationException ausgelöst, obwohl
        # der Telnet-Dialog noch nicht abgeschlossen war.
        from netmiko.cisco.cisco_ios import CiscoIosTelnet
        writes = []
        def standard_write(_, message):
            writes.append(message)
        with patch.object(CiscoIosTelnet, 'write_channel', standard_write, create=True):
            connection = AuditedCiscoIosTelnet()
            connection.username = 'cisco'
            connection.password = 'cisco'
            connection.write_channel('cisco\r')
            connection.write_channel('cisco\r')
            connection.write_channel('cisco\r')
        self.assertEqual(writes, ['cisco\r'] * 3)

    def test_rejected_login_has_non_secret_attempt_count(self):
        from netmiko.exceptions import NetmikoAuthenticationException
        self.device['credentials'] = [
            {'id': 42, 'username': 'admin', 'password': 'secret'},
            {'id': 43, 'username': 'cisco', 'password': 'another'},
        ]
        def reject(**kwargs):
            raise NetmikoAuthenticationException('Login failed')
        with patch.object(network_device, 'NetworkDevice', side_effect=reject):
            result = NetworkDevice.check(self.device, run_commands)
        self.assertEqual(result['status'], 'authentication_failed')
        self.assertEqual(result['login_attempts'], 3)  # inklusive passwortlosem Telnet-Fallback
        self.assertNotIn('secret', str(result))
        self.assertNotIn('another', str(result))

    def test_login_transcript_with_echoed_user_still_classifies_credentials(self):
        from netmiko.cisco.cisco_ios import CiscoIosTelnet
        connection = AuditedCiscoIosTelnet()
        connection.username = 'admin'
        connection.password = 'secret'
        with (patch.object(CiscoIosTelnet, 'read_channel', return_value='Username:', create=True),
              patch.object(CiscoIosTelnet, 'telnet_login',
                           return_value='Username: admin\r\nPassword: ********\r\nRouter>', create=True)):
            transcript = connection.telnet_login()
        self.assertIn('Router>', transcript)
        self.assertEqual(connection.authentication_method, 'username_password')

    def test_password_only_with_echoed_input_is_still_classified(self):
        from netmiko.cisco.cisco_ios import CiscoIosTelnet
        connection = AuditedCiscoIosTelnet()
        connection.username = ''
        connection.password = 'secret'
        with (patch.object(CiscoIosTelnet, 'read_channel', return_value='Password:', create=True),
              patch.object(CiscoIosTelnet, 'telnet_login',
                           return_value='Password: ********\r\nRouter>', create=True)):
            connection.telnet_login()
        self.assertEqual(connection.authentication_method, 'vty_password_only')

    def test_silent_telnet_is_woken_without_a_password_guess(self):
        from netmiko.cisco.cisco_ios import CiscoIosTelnet
        connection = AuditedCiscoIosTelnet()
        connection.TELNET_RETURN = '\r\n'
        connection.username = 'admin'
        connection.password = 'secret'
        writes = []
        # PuTTY zeigt erst nach Enter `Switch#`. Das vorab empfangene
        # Leerzeichen darf Netmiko nicht als Login-Fehler behandeln.
        responses = iter(['', '', 'Switch#'])
        def super_telnet_login(self, *args, **kwargs):
            return self.read_channel() or self.read_channel()
        with (patch.object(CiscoIosTelnet, 'read_channel',
                           side_effect=lambda: next(responses), create=True),
              patch.object(CiscoIosTelnet, 'write_channel',
                           side_effect=lambda msg: writes.append(msg), create=True),
              patch.object(CiscoIosTelnet, 'telnet_login', super_telnet_login, create=True),
              patch('network_device.time.sleep')):
            transcript = connection.telnet_login()
        self.assertIn('Switch#', transcript)
        self.assertEqual(writes, ['\r\n'])
        self.assertEqual(connection.authentication_method, 'no_login')

    def test_telnet_does_not_send_empty_password_to_existing_dialog(self):
        from netmiko.cisco.cisco_ios import CiscoIosTelnet
        connection = AuditedCiscoIosTelnet()
        connection.TELNET_RETURN = '\r\n'
        writes = []
        def super_telnet_login(self, *args, **kwargs):
            return self.read_channel() + '********\r\nSwitch>'
        with (patch.object(CiscoIosTelnet, 'read_channel',
                           return_value='Password:', create=True),
              patch.object(CiscoIosTelnet, 'write_channel',
                           side_effect=lambda msg: writes.append(msg), create=True),
              patch.object(CiscoIosTelnet, 'telnet_login', super_telnet_login, create=True)):
            transcript = connection.telnet_login()
        self.assertIn('Password:', transcript)
        self.assertEqual(writes, [])
        self.assertEqual(connection.authentication_method, 'vty_password_only')

    def test_telnet_prefetched_username_prompt_is_not_lost(self):
        from netmiko.cisco.cisco_ios import CiscoIosTelnet
        connection = AuditedCiscoIosTelnet()
        connection.TELNET_RETURN = '\r\n'
        def super_telnet_login(self, *args, **kwargs):
            first = self.read_channel()
            self.username = 'admin'
            return first + ' admin\r\nPassword: ********\r\nSwitch#'
        with (patch.object(CiscoIosTelnet, 'read_channel',
                           return_value='Username:', create=True),
              patch.object(CiscoIosTelnet, 'telnet_login', super_telnet_login, create=True)):
            transcript = connection.telnet_login()
        self.assertIn('Username:', transcript)
        self.assertEqual(connection.authentication_method, 'username_password')

    def test_login_banner_is_not_a_username_or_exec_prompt(self):
        from netmiko.cisco.cisco_ios import CiscoIosTelnet
        connection = AuditedCiscoIosTelnet()
        def standard_login(self, **patterns):
            import re
            self.assert_patterns = patterns
            assert not re.search(patterns['username_pattern'], 'Login to lab only', re.I)
            assert not re.search(patterns['pwd_pattern'], 'Password required by policy', re.I)
            assert not re.search(patterns['pri_prompt_terminator'], 'Welcome to the lab #')
            assert re.search(patterns['pri_prompt_terminator'], 'Router#')
            assert re.search(patterns['username_pattern'], 'Username:', re.I)
            assert re.search(patterns['pwd_pattern'], 'Password:', re.I)
            return 'Router#'
        with (patch.object(CiscoIosTelnet, 'read_channel', return_value='Login to lab only\nRouter#', create=True),
              patch.object(CiscoIosTelnet, 'telnet_login', standard_login, create=True)):
            connection.telnet_login()
        self.assertEqual(connection.authentication_method, 'no_login')

    def test_unknown_prompt_failure_not_reported_as_password_rejection(self):
        from netmiko.cisco.cisco_ios import CiscoIosTelnet
        from netmiko.exceptions import NetmikoAuthenticationException
        connection = AuditedCiscoIosTelnet()
        with (patch.object(CiscoIosTelnet, 'read_channel', return_value='Welcome', create=True),
              patch.object(CiscoIosTelnet, 'telnet_login', side_effect=NetmikoAuthenticationException('Login failed'), create=True)):
            with self.assertRaises(UnverifiedTelnetSession):
                connection.telnet_login()

    def test_exec_prompt_rechecked_after_syslog(self):
        connection = AuditedCiscoIosTelnet()
        connection.find_prompt = unittest.mock.Mock(side_effect=['%LINK-3-UPDOWN: interface changed', 'Router#'])
        with patch('network_device.time.sleep'):
            self.assertEqual(connection.verified_exec_prompt(), 'Router#')
        self.assertEqual(connection.find_prompt.call_count, 2)

    def test_login_prompt_rejected_as_exec_mode(self):
        connection = AuditedCiscoIosTelnet()
        connection.find_prompt = lambda: 'Password:'
        connection.send_command_timing = lambda *a, **k: self.fail('Should not send CLI to password prompt')
        with self.assertRaises(UnverifiedTelnetSession):
            connection.session_preparation()


if __name__ == '__main__':
    unittest.main()
