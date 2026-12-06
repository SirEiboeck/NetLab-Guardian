"""Regressions gegen unterschiedliche Cisco-Familien statt ein Einzelmodell."""
import sys
import unittest
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'python_scripts'))
import test_device_checker  # Netmiko-Stubs
from commands import extract_device_metadata


class MultiPlatformMetadataTests(unittest.TestCase):
    def test_ios_router_uses_active_image_and_classifies_cisco_prefixed_pid(self):
        data = extract_device_metadata({
            'show version': '''Cisco IOS Software, C2900 Software (C2900-UNIVERSALK9-M), Version 15.2(4)M6a, RELEASE SOFTWARE
R-7-Siia uptime is 3 weeks, 2 days, 1 hour, 4 minutes
System image file is "flash0:c2900-universalk9-mz.SPA.152-4.M6a.bin"
cisco CISCO2901/K9 (revision 1.0) with 491520K/32768K bytes of memory.
Processor board ID FCZ184492UM''',
        }, 'R-7-Siia#')
        self.assertEqual(data['device_type'], 'Router')
        self.assertEqual(data['os_family'], 'Cisco IOS')
        self.assertEqual(data['firmware'], '15.2(4)M6a')
        self.assertEqual(data['software_image'], 'flash0:c2900-universalk9-mz.SPA.152-4.M6a.bin')
        self.assertIn('3 weeks', data['uptime'])
        self.assertEqual(data['model'], 'CISCO2901/K9')

    def test_ios_switch_variant_inventory(self):
        data = extract_device_metadata({
            'show version': '''Cisco IOS Software, C2960 Software (C2960-LANBASEK9-M), Version 12.2(55)SE12
Switch uptime is 1 year, 8 weeks, 4 days
System image file is "flash:/c2960-lanbasek9-mz.122-55.SE12.bin"''',
            'show inventory': 'NAME: "1", DESCR: "WS-C2960X-48FPS-L"\nPID: WS-C2960X-48FPS-L, VID: V02, SN: FOC12345678',
        }, 'SW-01#')
        self.assertEqual(data['device_type'], 'Switch')
        self.assertEqual(data['model'], 'WS-C2960X-48FPS-L')
        self.assertEqual(data['uptime'], '1 year, 8 weeks, 4 days')
        self.assertEqual(data['hostname'], 'Switch')  # CLI-Hostname hat Vorrang vor Prompt

    def test_ios_xe_inventory_and_os_from_cli(self):
        data = extract_device_metadata({
            'show version': 'Cisco IOS XE Software, Version 17.12.02\nSW-LAB uptime is 1 day, 1 hour, 1 minute',
            'show inventory': 'NAME: "Chassis", DESCR: "Switch"\nPID: C9300L-48P-4X, VID: V01, SN: FOC1234ABCD',
        }, 'SW-LAB#')
        self.assertEqual(data['device_type'], 'Switch')
        self.assertEqual(data['os_family'], 'Cisco IOS XE')
        self.assertEqual(data['firmware'], '17.12.02')
        self.assertEqual(data['uptime'], '1 day, 1 hour, 1 minute')
        self.assertNotIn('software_image', data)

    def test_nxos_system_image_and_inventory_model(self):
        data = extract_device_metadata({
            'show version': '''Cisco Nexus Operating System (NX-OS) Software
NXOS: version 10.2(3)
system image file is: bootflash:///nxos.10.2.3.bin
Kernel uptime is 7 day(s), 14 hour(s), 8 minute(s)''',
            'show inventory': 'NAME: "Chassis", DESCR: "Switch"\nPID: N9K-C93180YC-FX3, VID: V01, SN: FOX12345678',
        }, 'N9K-SW#')
        self.assertEqual(data['device_type'], 'Switch')
        self.assertEqual(data['os_family'], 'Cisco NX-OS')
        self.assertEqual(data['firmware'], '10.2(3)')
        self.assertEqual(data['software_image'], 'bootflash:///nxos.10.2.3.bin')
        self.assertEqual(data['hostname'], 'N9K-SW')  # nicht fälschlich "Kernel"

    def test_nxos_system_uptime_fallback(self):
        data = extract_device_metadata({
            'show version': 'Cisco Nexus Operating System (NX-OS) Software\nNXOS: version 9.3(10)',
            'show system uptime': 'System uptime: 20 days, 1 hour, 3 minutes',
            'show inventory': 'NAME: "Chassis", DESCR: "Switch"\nPID: N3K-C3172PQ-10GE, VID: V01, SN: FOC12345678',
        }, 'NX#')
        self.assertEqual(data['uptime'], '20 days, 1 hour, 3 minutes')
        self.assertEqual(data['device_type'], 'Switch')

    def test_ios_xr_and_generic_router_family(self):
        data = extract_device_metadata({
            'show version': 'Cisco IOS XR Software, Version 7.8.2 LNT\nSystem uptime is 5 hours 25 minutes',
            'show inventory': 'NAME: "Chassis", DESCR: "Router"\nPID: NCS5508, VID: V01, SN: FOC12345678',
        }, 'PE-1#')
        self.assertEqual(data['os_family'], 'Cisco IOS XR')
        self.assertEqual(data['device_type'], 'Router')
        self.assertEqual(data['uptime'], '5 hours 25 minutes')
        self.assertEqual(data['firmware'], '7.8.2')

    def test_filtered_version_lines_are_enough_to_fill_missing_fields(self):
        data = extract_device_metadata({
            'show version': 'Cisco IOS Software, Version 15.4(3)M',
            'show version | include image': 'System image file is "flash0:c2900.bin"',
            'show version | include uptime': 'R2 uptime is 14 hours',
        }, 'R2#')
        self.assertEqual(data['software_image'], 'flash0:c2900.bin')
        self.assertEqual(data['uptime'], '14 hours')

    def test_named_module_does_not_become_main_chassis(self):
        data = extract_device_metadata({
            'show version': 'Cisco IOS Software, Version 15.2(4)',
            'show inventory': 'NAME: "Fan Tray 1", DESCR: "System fan"\nPID: FAN-1234, VID: V02, SN: FAN1234',
        }, 'Switch#')
        self.assertNotIn('model', data)
        self.assertNotIn('serial_number', data)

    def test_inventory_and_platform_without_name_block_support_direct_identifiers(self):
        data = extract_device_metadata({
            'show version': 'Cisco IOS Software, Version 15.2(2)E4',
            'show inventory': 'PID: WS-C2960-24TT-L\nSystem Serial Number: FOC98765432',
        }, 'Switch#')
        self.assertEqual(data['model'], 'WS-C2960-24TT-L')
        self.assertEqual(data['serial_number'], 'FOC98765432')
        self.assertEqual(data['device_type'], 'Switch')
        platform = extract_device_metadata({
            'show version': 'Cisco IOS Software, Version 15.2(2)E4',
            'show platform': 'Model: C2960-24TT-L\nSerial Number: FOC98765432',
        }, 'Switch#')
        self.assertEqual(platform['model'], 'C2960-24TT-L')
        self.assertEqual(platform['serial_number'], 'FOC98765432')

    def test_running_config_hostname_fallback_for_partial_show_version(self):
        data = extract_device_metadata({
            'show version': 'Cisco IOS Software, Version 15.2(2)E4',
            'show running-config | include ^hostname': 'hostname LAB-C2960',
        }, '')
        self.assertEqual(data['hostname'], 'LAB-C2960')
        self.assertNotIn('uptime', data)
        self.assertNotIn('software_image', data)

    def test_begin_uptime_restores_lost_version_lines(self):
        data = extract_device_metadata({
            'show version': 'Cisco IOS Software, Version 15.2(2)E4',
            'show version | begin uptime': (
                'Switch uptime is 6 hours, 31 minutes\n'
                'System image file is "flash:/c2960x-universalk9-mz.152-2.E4.bin"'
            ),
        }, 'Switch#')
        self.assertEqual(data['hostname'], 'Switch')
        self.assertEqual(data['uptime'], '6 hours, 31 minutes')
        self.assertEqual(data['software_image'], 'flash:/c2960x-universalk9-mz.152-2.E4.bin')

    def test_uptime_variants_and_normalized_cli_output(self):
        from commands import get_device_uptime
        from command_runner import CommandRunner
        class Device:
            def command(self, cmd, timeout=None):
                return {'show version | include Uptime': '\x1b[0mSystem Uptime: 6 hours, 31 minutes\r\r\n'}.get(cmd, '% Invalid input detected')
        runner = CommandRunner(Device())
        self.assertEqual(runner.run(get_device_uptime), '6 hours, 31 minutes')
        self.assertEqual(runner.log[-1]['command'], 'show version | include Uptime')

    def test_no_invented_image_from_boot_variable_or_missing_data(self):
        data = extract_device_metadata({
            'show version': 'Cisco IOS XE Software, Version 16.9.5',
            'show boot': 'BOOT variable = flash:old-image.bin',
        }, 'Cisco#')
        self.assertNotIn('software_image', data)
        self.assertNotIn('uptime', data)
        self.assertNotIn('device_type', data)

    def test_modelfamily_classification_legacy_variants(self):
        for model, expected in (
            ('C3560CX-8PC-S', 'Switch'),
            ('C3650-48PD', 'Switch'),
            ('C9800-40-K9', 'Sonstiges'),
            ('CISCO2911/K9', 'Router'),
            ('ASR1001-X', 'Router'),
            ('ISR4331/K9', 'Router'),
        ):
            with self.subTest(model=model):
                got = extract_device_metadata({'show version': f'Cisco IOS Software, Version 15.2(4)\nModel Number: {model}'},
                                              'Lab#')
                self.assertEqual(got.get('device_type'), expected)

    def test_virtual_ios_models_use_normal_device_classes(self):
        for model, image, expected in (
            ('IOSv', 'vios-adventerprisek9-m', 'Router'),
            ('IOSvL2', 'vios_l2-adventerprisek9-m', 'Switch'),
            ('IOSv', 'vios_l2-adventerprisek9-m', 'Switch'),
        ):
            with self.subTest(model=model, image=image):
                got = extract_device_metadata({'show version': (
                    f'Cisco IOS Software, Version 15.7(3)M3\n'
                    f'cisco {model} (revision 1.0) with 512K bytes of memory.\n'
                    f'System image file is "flash0:/{image}"\n'
                    'Processor board ID: LAB12345678')}, 'Lab#')
                self.assertEqual(got['device_type'], expected)
                self.assertEqual(got['serial_number'], 'LAB12345678')

    def test_invalid_inventory_serial_does_not_hide_valid_version_serial(self):
        for placeholder in ('', '0000000000', 'FFFFFFFF', 'N/A', '1234567890', 'UNKNOWN'):
            with self.subTest(placeholder=placeholder):
                got = extract_device_metadata({
                    'show inventory': f'NAME: "Chassis", DESCR: "Router"\nPID: IOSv, VID: V01, SN: {placeholder}\nNext line',
                    'show version': 'Processor board ID LAB12345678',
                })
                self.assertEqual(got['serial_number'], 'LAB12345678')

    def test_blank_serial_line_never_consumes_next_line(self):
        got = extract_device_metadata({'show version': 'Processor board ID  \nSystem image file is "flash0:/ios.bin"',
            'show inventory': 'NAME: "Chassis", DESCR: "Router"\nPID: IOSv, VID: V01, SN: \nNext line'})
        self.assertNotIn('serial_number', got)

    def test_placeholder_version_serial_uses_udi(self):
        got = extract_device_metadata({'show version': 'System Serial Number: 0000000000\nProcessor board ID UNKNOWN',
            'show license udi': 'PID: IOSv, SN: LAB12345678'})
        self.assertEqual(got['serial_number'], 'LAB12345678')

    def test_repeated_serial_line_can_supply_valid_value(self):
        got = extract_device_metadata({'show version': 'System Serial Number: N/A\nSystem Serial Number: LAB12345678'})
        self.assertEqual(got['serial_number'], 'LAB12345678')

    def test_serial_fallback_continues_after_placeholder(self):
        from commands import get_device_serial
        from command_runner import CommandRunner
        class Device:
            def command(self, cmd, timeout=None):
                return {'show version | include Processor': 'Processor board ID 0000000000',
                        'show version | include Serial': 'System Serial Number: LAB12345678'}.get(cmd, '% Invalid input detected')
        runner = CommandRunner(Device())
        self.assertEqual(runner.run(get_device_serial), 'LAB12345678')
        self.assertEqual(runner.log[-1]['command'], 'show version | include Serial')

    def test_platform_serial_fallback_even_if_model_already_known(self):
        from commands import run_commands
        from network_device import PLATFORM_SUMMARY_COMMAND
        from types import SimpleNamespace
        class Device:
            connection = SimpleNamespace(verified_login_prompt='Lab#')
            def command(self, cmd, timeout=None):
                return {'show version': 'Cisco IOS Software, Version 15.7(3)M3\nModel Number: IOSv',
                        'show platform': 'Chassis Serial Number: LAB12345678',
                        PLATFORM_SUMMARY_COMMAND: 'Chassis Serial Number: LAB12345678'}.get(cmd, '% Invalid input detected')
        result = run_commands(Device(), {})
        self.assertEqual(result['metadata']['serial_number'], 'LAB12345678')
        self.assertEqual(result['metadata']['device_type'], 'Router')

if __name__ == '__main__':
    unittest.main()
