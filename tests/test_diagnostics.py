"""Lokale Diagnose- und Protokolltests ohne reale Telnet-Verbindung."""
import sys
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "python_scripts"))
import test_device_checker  # Netmiko-Stubs für Offline-Tests
from main import parse_devices
from commands import (check_version, check_inventory, check_environment, check_fans,
                      check_power, check_temperature, check_boot, check_hardware_log,
                      check_processes, check_control_processor)
from command_runner import CommandRunner, fallback_command, NOT_FOUND
from command_runner import command_unsupported


class FakeDevice:
    def __init__(self, outputs):
        self.outputs = outputs

    def command(self, command, timeout=None):
        return self.outputs.get(command, '% Invalid input detected')


def interpret(outputs):
    runner = CommandRunner(FakeDevice(outputs))
    checks = {variant.command: check for check in (
        check_version, check_inventory, check_environment, check_fans, check_power,
        check_temperature, check_boot, check_hardware_log, check_processes, check_control_processor,
    ) for variant in check.variants}
    for command in outputs:
        if command in runner.handled:
            continue
        if command in checks:
            runner.run(checks[command])
        else:
            @fallback_command(fallback_id=0, command=command, use_fallback=False)
            def check(fallback_id, output):
                return None, 'Keine Auswerteregel hinterlegt', NOT_FOUND
            runner.run(check)
    return runner.result({})


class DiagnosticTests(unittest.TestCase):
    def test_boot_fallback_on_unusable_but_valid_cli_output(self):
        result = interpret({'show boot': 'Unrelated output',
                            'show bootvar': 'BOOT variable = flash:ios.bin\nManual boot: yes'})
        self.assertEqual([row['command'] for row in result['command_results']], ['show boot', 'show bootvar'])
        self.assertEqual([row['status'] for row in result['command_results']], ['not_parsable', 'findings'])
        self.assertEqual(result['evaluated_commands'], ['show bootvar'])
        self.assertEqual(result['issues'][0]['code'], 'manual_boot')
        self.assertEqual(result['issues'][0]['command'], 'show bootvar')

    def test_version_crash_retains_existing_incident_id(self):
        result = interpret({'show version': 'Cisco IOS Software, Version 15.2\nLast reload reason: watchdog'})
        self.assertEqual(result['command_results'][0]['status'], 'findings')
        self.assertTrue(result['issues'][0]['code'].startswith('reload_reason.'))
        self.assertEqual(result['issues'][0]['details'], 'watchdog')

    def test_large_diagnostic_output_is_not_marked_fully_evaluated(self):
        result = interpret({'show platform software': '\n'.join(f'Process crashed {i}' for i in range(151))})
        self.assertEqual(result['command_results'][0]['status'], 'failed')
        self.assertEqual(result['evaluated_commands'], [])
        self.assertEqual(len(result['issues']), 150)

    def test_command_log_covers_all_outcomes_without_raw_output(self):
        result = interpret({
            "show version": "Cisco IOS Software, Version 15.2(4)\nRouter uptime is 5 hours",
            "show jasjoskj": "% Invalid input detected at '^' marker.",
            "show ip int brief": "GigabitEthernet0/0 10.1.1.1 YES manual up up",
            "show arp": "",
            "show environment": "Fan 1 Failed\nFan 2 OK",
        })
        by_name = {item["command"]: item["status"] for item in result["command_results"]}
        self.assertEqual(by_name, {
            "show version": "success",
            "show jasjoskj": "unrecognised",
            "show ip int brief": "not_parsable",
            "show arp": "no_output",
            "show environment": "findings",
        })
        self.assertEqual(result["evaluated_commands"], ["show version", "show environment"])
        self.assertEqual(len(result["issues"]), 1)
        self.assertNotIn("Fan 1 Failed", repr(result["command_results"]))

    def test_unknown_version_never_signals_healthy(self):
        result = interpret({"show version": "help\nunsupported unrelated output"})
        self.assertEqual(result["command_results"][0]["status"], "not_parsable")
        self.assertNotIn("show version", result["evaluated_commands"])
        self.assertTrue(any(x["code"] == "execution_failed" for x in result["issues"]))

    def test_ios_fault_checks_still_active(self):
        result = interpret({"show environment": "Fan 1 Failed\nFan 2 OK"})
        self.assertEqual(result["issues"][0]["message"], "Hardwarezustand auffällig")
        self.assertEqual(result["command_results"][0]["status"], "findings")

    def test_unrecognised_variants(self):
        for output in ("% Invalid input detected at '^' marker.",
                       "% Unrecognized command", "% Unrecognised command", "% Unknown command"):
            with self.subTest(output=output):
                self.assertTrue(command_unsupported(output))

    def test_optional_cli_syntax_error_is_not_an_incident(self):
        result = interpret({
            'show version': 'Cisco IOS Software, Version 15.2(4)\nRouter uptime is 5 hours',
            'show platform': '% Error: This command does not apply',
            'show boot': '% Authorization failed',
        })
        self.assertEqual(result['issues'], [])
        self.assertEqual(result['status'], 'ok')
        self.assertNotIn('show boot', result['evaluated_commands'])

    def test_env_table_with_section_header_detects_fan(self):
        result = interpret({
            'show environment fan': 'Fan Status\n1 OK\n2 Failed\n3 Not Present'
        })
        self.assertEqual(result['command_results'][0]['status'], 'findings')
        self.assertEqual(len(result['issues']), 1)

    def test_2960x_temperature_state_not_threshold(self):
        result = interpret({'show env all': 'FAN is OK\nSystem Temperature State: GREEN\nYellow Threshold : 65 Degree Celsius\nRed Threshold : 75 Degree Celsius'})
        self.assertFalse(result['issues'])
        self.assertIn('show env all', result['evaluated_commands'])
        result = interpret({'show env all': 'FAN is OK\nSystem Temperature State: RED\nRed Threshold : 75 Degree Celsius'})
        self.assertEqual(len(result['issues']), 1)
        self.assertIn('State: RED', result['issues'][0]['details'])

    def test_env_header_without_status_is_not_a_success(self):
        result = interpret({'show environment': 'Temperature status\nRed Threshold : 75 Degree Celsius', 'show env all': 'FAN is OK'})
        self.assertEqual(result['command_results'][0]['status'], 'not_parsable')
        self.assertIn('show env all', result['evaluated_commands'])

    def test_power_status_and_built_in_supply_table(self):
        result = interpret({'show env all': 'SW PID Serial# Status Sys Pwr PoE Pwr Watts\n1 Built-in Bad'})
        self.assertEqual(len(result['issues']), 1)
        self.assertIn('Built-in Bad', result['issues'][0]['details'])

    def test_legacy_inventory_without_name_has_no_health_claim(self):
        result = interpret({'show inventory': 'PID: WS-C2960X-24PS-L\nSystem Serial Number: FOC12345678'})
        self.assertEqual(result['command_results'][0]['status'], 'success')
        self.assertNotIn('show inventory', result['evaluated_commands'])
        self.assertEqual(result['issues'], [])

    def test_process_table_is_not_a_broken_inventory_component(self):
        version = 'Cisco IOS Software, Version 15.2(4)\nRouter uptime is 5 hours'
        row = '47 0 1 0 0.00% 0.00% 0.00% 0 Critical Bkgnd'
        result = interpret({'show version': version, 'show inventory': row})
        self.assertEqual(result['issues'], [])
        self.assertNotIn('show inventory', result['evaluated_commands'])
        self.assertEqual(result['command_results'][1]['status'], 'not_parsable')
        self.assertIn('show inventory', result['skipped_commands'])

    def test_valid_inventory_with_real_fault_still_detected(self):
        inventory = ('NAME: "Fan Tray 1", DESCR: "System fan"\n'
                     'PID: FAN-1234, VID: V02, SN: ABC123\n'
                     'Status: Failed')
        result = interpret({'show inventory': inventory})
        self.assertEqual(result['command_results'][0]['status'], 'findings')
        self.assertEqual(len(result['issues']), 1)
        self.assertIn('Fan Tray 1', result['issues'][0]['details'])

    def test_credential_ids_survive_config_parser(self):
        config = parse_devices({
            "credentials": [{"id": 71, "username": "admin", "password": "hidden"}],
            "defaults": {"port": 23, "device_type": "cisco_ios_telnet", "commands": ["show version"]},
            "devices": {"10.78.2.9": {}},
        })
        self.assertEqual(config["10.78.2.9"]["credentials"][0]["id"], 71)


if __name__ == "__main__":
    unittest.main()
