"""Offline-Tests der neuen Decorator-Schnittstelle."""
import unittest
from unittest.mock import patch
import test_device_checker  # vorhandene Netmiko-Stubs
from command_runner import CommandRunner, fallback_command, SUCCESS, NOT_FOUND, FAILED, NEXT_FALLBACK
from network_device import CliCommandTimeout, CliSessionUnusable
from commands import run_commands


class FakeDevice:
    def __init__(self, outputs):
        self.outputs = outputs
        self.calls = []

    def command(self, command, timeout=None):
        self.calls.append((command, timeout))
        output = self.outputs[command]
        if isinstance(output, Exception):
            raise output
        return output


def hostname(fallback_id, output):
    if output is None:
        return None, 'Kein Hostname', NOT_FOUND
    return output, 'Hostname gefunden', SUCCESS


class FallbackTests(unittest.TestCase):
    def test_explicit_next_fallback_on_valid_but_unusable_output(self):
        @fallback_command(fallback_id=8, command='show b', use_fallback=False)
        @fallback_command(fallback_id=3, command='show a', use_fallback=True, throw_error=True)
        def check(fallback_id, output):
            if fallback_id == 3:
                return {'issues': [{'code': 'discard_me'}], 'evaluated_commands': ['show a']}, 'Format passt nicht', NEXT_FALLBACK
            return output, 'OK', SUCCESS
        device = FakeDevice({'show a': 'unusable', 'show b': 'usable'})
        runner = CommandRunner(device)
        self.assertEqual(runner.run(check), 'usable')
        self.assertEqual(device.calls, [('show a', 75), ('show b', 75)])
        self.assertEqual(runner.log[0]['status'], NOT_FOUND)
        self.assertEqual(runner.log[0]['detail'], 'Format passt nicht')
        self.assertEqual(runner.issues, [])
        self.assertEqual(runner.evaluated, [])

    def test_explicit_next_fallback_respects_disabled_flag(self):
        @fallback_command(1, 'show b')
        @fallback_command(0, 'show a', use_fallback=False, throw_error=True)
        def check(fallback_id, output):
            return None, 'Format passt nicht', NEXT_FALLBACK
        device = FakeDevice({'show a': 'unusable'})
        runner = CommandRunner(device)
        self.assertIsNone(runner.run(check))
        self.assertEqual(device.calls, [('show a', 75)])
        self.assertEqual(runner.issues[0]['code'], 'execution_failed')
        self.assertIn('show a', runner.issues[0]['details'])

    def test_explicit_next_fallback_without_remaining_variant(self):
        @fallback_command(0, 'show a', use_fallback=True, throw_error=False)
        def check(fallback_id, output):
            return None, 'Format passt nicht', NEXT_FALLBACK
        runner = CommandRunner(FakeDevice({'show a': 'unusable'}))
        self.assertIsNone(runner.run(check))
        self.assertEqual(runner.log[0]['status'], NOT_FOUND)
        self.assertFalse(runner.issues)

    def test_numeric_fallback_id_order_and_regex_fallback(self):
        check = fallback_command(9, 'show c', r'^hostname (.+)$', 4, False)(hostname_copy())
        check = fallback_command(2, 'show b', r'^hostname (.+)$', 3)(check)
        check = fallback_command(0, 'show a', r'^hostname (.+)$', 2, throw_error=True)(check)
        device = FakeDevice({'show a': '% Invalid input detected', 'show b': 'nothing',
                             'show c': 'line\nhostname LAB-SW\nother'})
        runner = CommandRunner(device)
        self.assertEqual(runner.run(check), 'LAB-SW')
        self.assertEqual(device.calls, [('show a', 2), ('show b', 3), ('show c', 4)])
        self.assertEqual([r['status'] for r in runner.log], ['unrecognised', NOT_FOUND, SUCCESS])
        self.assertEqual(runner.issues, [])
        self.assertEqual(runner.completed, ['show a', 'show c'])
        self.assertEqual(runner.evaluated, [])  # Metadaten schließen keine Hardware-Incidents.

    def test_stop_after_invalid_command_when_disabled(self):
        @fallback_command(1, 'show b', throw_error=True)
        @fallback_command(0, 'show a', use_fallback=False, throw_error=False)
        def check(fallback_id, output):
            return hostname(fallback_id, output)
        device = FakeDevice({'show a': '% Unknown command'})
        runner = CommandRunner(device)
        self.assertIsNone(runner.run(check))
        self.assertEqual(device.calls, [('show a', 75)])
        self.assertEqual(runner.issues, [])
        self.assertTrue(runner.log[0]['optional'])

    def test_timeout_then_fallback_and_exact_timeout(self):
        @fallback_command(1, 'show b', r'hostname (.+)', timeout=7, use_fallback=False)
        @fallback_command(0, 'show a', timeout=3, throw_error=True)
        def check(fallback_id, output):
            return hostname(fallback_id, output)
        device = FakeDevice({'show a': CliCommandTimeout('private raw prompt'), 'show b': 'hostname LAB'})
        runner = CommandRunner(device)
        self.assertEqual(runner.run(check), 'LAB')
        self.assertEqual(device.calls, [('show a', 3), ('show b', 7)])
        self.assertIn('3 Sekunden', runner.log[0]['detail'])
        self.assertNotIn('private raw prompt', repr(runner.log))
        self.assertTrue(runner.log[0]['optional'])
        self.assertFalse(runner.issues)

    def test_required_final_failure_and_actual_command(self):
        @fallback_command(3, 'show b', timeout=8, throw_error=True, use_fallback=False)
        @fallback_command(0, 'show a', timeout=2)
        def check(fallback_id, output):
            return None, 'Nicht gefunden', NOT_FOUND
        device = FakeDevice({'show a': '% Invalid input detected', 'show b': CliCommandTimeout()})
        runner = CommandRunner(device)
        runner.run(check)
        result = runner.result({})
        self.assertEqual(result['status'], 'error')
        self.assertFalse(runner.log[-1]['optional'])
        self.assertEqual(result['issues'][0]['command'], 'show a')
        self.assertIn('show b', result['issues'][0]['details'])
        self.assertIn('8 Sekunden', result['issues'][0]['details'])
        self.assertEqual(result['evaluated_commands'], [])

    def test_unusable_session_not_confused_with_timeout(self):
        @fallback_command(0, 'show a', timeout=5, throw_error=True)
        def check(fallback_id, output):
            self.fail('Befehl wurde nicht gesendet')
        runner = CommandRunner(FakeDevice({'show a': CliSessionUnusable()}))
        runner.run(check)
        self.assertEqual(runner.log[0]['status'], 'skipped')
        self.assertIn('nicht gesendet', runner.log[0]['detail'])
        self.assertEqual(runner.result({})['status'], 'error')

    def test_optional_callback_exception_falls_back(self):
        @fallback_command(1, 'show b', use_fallback=False)
        @fallback_command(0, 'show a')
        def check(fallback_id, output):
            if fallback_id == 0:
                raise ValueError('raw sensitive data')
            return output, 'OK', SUCCESS
        runner = CommandRunner(FakeDevice({'show a': 'a', 'show b': 'b'}))
        self.assertEqual(runner.run(check), 'b')
        self.assertEqual(runner.log[0]['status'], FAILED)
        self.assertNotIn('raw sensitive data', str(runner.log))
        self.assertFalse(runner.issues)

    def test_empty_output_passes_none_and_does_not_count_as_success(self):
        @fallback_command(0, 'show a', use_fallback=False)
        def check(fallback_id, output):
            self.assertIsNone(output)
            return None, 'Keine Ausgabe', NOT_FOUND
        runner = CommandRunner(FakeDevice({'show a': '  '}))
        self.assertIsNone(runner.run(check))
        self.assertEqual(runner.log[0]['status'], 'no_output')
        self.assertFalse(runner.issues)

    def test_duplicate_fallback_ids_and_invalid_commands_rejected(self):
        with self.assertRaises(ValueError):
            fallback_command(0, 'show a')(fallback_command(0, 'show b')(hostname_copy()))
        for command in ('configure terminal', 'show a\nreload', 'show run | redirect flash:file'):
            with self.subTest(command=command), self.assertRaises(ValueError):
                fallback_command(0, command)

    def test_same_command_not_sent_twice(self):
        @fallback_command(1, 'show a', use_fallback=False)
        @fallback_command(0, 'show a')
        def check(fallback_id, output):
            return (None, 'Kein Treffer', NOT_FOUND) if fallback_id == 0 else (output, 'OK', SUCCESS)
        device = FakeDevice({'show a': 'value'})
        runner = CommandRunner(device)
        self.assertEqual(runner.run(check), 'value')
        self.assertEqual(len(device.calls), 1)

    def test_registered_check_runs_and_config_cannot_bypass_stop(self):
        @fallback_command(1, 'show never', use_fallback=False)
        @fallback_command(0, 'show custom', use_fallback=False)
        def check(fallback_id, output):
            return None, 'Nicht gefunden', NOT_FOUND
        fake = test_device_checker.FakeConnection('no_login')
        with patch.object(fake, 'command', wraps=fake.command) as read, patch('commands.CHECKS', [check]):
            result = run_commands(fake, {'commands': ['show never'], 'device_type': 'cisco_ios_telnet'})
        self.assertIn('show custom', fake.calls)
        self.assertNotIn('show never', fake.calls)
        self.assertTrue(any(row['command'] == 'show custom' for row in result['command_results']))


def hostname_copy():
    # Jede Decorator-Kette verwendet ihre eigene Funktion.
    return lambda fallback_id, output: hostname(fallback_id, output)


if __name__ == '__main__':
    unittest.main()
