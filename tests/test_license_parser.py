"""Cisco-Lizenztyp aus belegten SHOW-Daten, ohne abgelaufene Lizenzen."""
import sys
import unittest
from pathlib import Path
sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'python_scripts'))
import test_device_checker  # Netmiko-Stubs
from commands import parse_license
from commands import extract_device_metadata


LEGACY = '''Index 1 Feature: lanlite
         Period left: 0 minute 0 second
Index 2 Feature: lanbase
         Period left: Life time
         License Type: Permanent
         License State: Active, In Use
         License Priority: Medium
         License Count: Non-Counted
'''


class LicenseParserTests(unittest.TestCase):
    def test_user_sample_active_lanbase_ignores_expired_lanlite(self):
        result = parse_license({'show license': LEGACY})
        self.assertEqual(result, {
            'license_name': 'LAN Base', 'license_type': 'Permanent',
            'license_state': 'Active, In Use', 'license_validity': 'Life time',
        })
        data = extract_device_metadata({'show license': LEGACY}, 'Switch#')
        self.assertEqual(data['license_name'], 'LAN Base')
        self.assertEqual(data['license_validity'], 'Life time')

    def test_inactive_and_expired_packages_are_not_assigned(self):
        data = parse_license({'show license': '''Index 1 Feature: lanlite
        Period left: 0 minute 0 second
        License Type: Evaluation
        License State: Active, Not in Use
        '''})
        self.assertEqual(data, {})

    def test_multiple_active_features_first_explicitly_used(self):
        raw = '''Index 1 Feature: ipbase
        License Type: Evaluation
        License State: Active, Not in Use
        Index 2 Feature: ipservices
        License Type: Permanent
        License State: Active, In Use
        '''
        self.assertEqual(parse_license({'show license': raw})['license_name'], 'IP Services')

    def test_fallback_to_current_license_level_in_show_version(self):
        data = parse_license({'show version': '''License Level: network-advantage
License Type: Permanent
Next reload license Level: network-essentials'''})
        self.assertEqual(data['license_name'], 'Network Advantage')
        self.assertNotIn('license_state', data)
        self.assertEqual(data['license_type'], 'Permanent')

    def test_smart_summary_requires_explicit_in_use(self):
        data = parse_license({'show license summary': '''Smart Licensing Usage:
License Usage:
  Network Essentials (network-essentials)     1   IN USE
  DNA Advantage (dna-advantage)              0   NOT IN USE
'''})
        self.assertEqual(data['license_name'], 'Network Essentials')
        self.assertEqual(data['license_state'], 'In Use')

    def test_right_to_use_table(self):
        data = parse_license({'show license right-to-use': '''Slot#  License Name    Type       usage-duration(y:m:d)  In-Use  EULA
1      lanbase        permanent  0:0:7                  yes     yes
'''})
        self.assertEqual(data['license_name'], 'LAN Base')
        self.assertEqual(data['license_type'], 'permanent')

    def test_2960x_license_name_on_separate_line(self):
        raw = """Index 1
    License Name: lanlite
    License Type: Permanent
    License State: Inactive
Index 2
    License Name: lanbase
    Period left: 0 minute 0 second
    License Type: Permanent
    License State: Active, In use
"""
        self.assertEqual(parse_license({'show license': raw}), {
            'license_name': 'LAN Base', 'license_type': 'Permanent',
            'license_state': 'Active, In use', 'license_validity': 'Permanent',
        })

    def test_right_to_use_summary_uses_current_not_next_reload(self):
        raw = """License Name                  Type          Period left
lanlite                       Permanent     0 minute 0 second
lanbase                       Permanent     0 minute 0 second
License Level In Use: lanbase
License Level on Reboot: lanlite"""
        self.assertEqual(parse_license({'show license right-to-use summary': raw}), {
            'license_name': 'LAN Base', 'license_state': 'In Use',
            'license_type': 'Permanent', 'license_validity': 'Permanent',
        })

    def test_legacy_2811_feature_set_from_filtered_image(self):
        data = extract_device_metadata({'show version | include image':
            'System image file is "flash:c2800nm-adventerprisek9-mz.124-24.T2.bin"'})
        self.assertEqual(data['software_feature_set'], 'Advanced Enterprise Services')
        self.assertNotIn('license_name', data)

    def test_universal_image_does_not_imply_a_feature_set(self):
        data = extract_device_metadata({'show version':
            'System image file is "flash:c2800nm-universalk9-mz.124-24.T2.bin"'})
        self.assertNotIn('software_feature_set', data)

    def test_no_license_from_command_help_or_invalid_input(self):
        for raw in ('% Invalid input detected at ^ marker.',
                    'Switch#show license ?\nEULA  Display agreement\nfile Show file'):
            self.assertEqual(parse_license({'show license':raw}), {})


if __name__ == '__main__':
    unittest.main()
