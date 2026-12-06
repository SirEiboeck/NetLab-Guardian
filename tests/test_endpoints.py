import sys
import unittest
from pathlib import Path
from unittest.mock import patch
sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'python_scripts'))
from main import parse_devices
from pool_manager import DevicePool

class EndpointTests(unittest.TestCase):
    def test_same_ip_different_ports_remain_independent(self):
        data = {'defaults': {'port': 23, 'device_type': 'cisco_ios_telnet', 'commands': ['show version']},
                'credentials': [], 'devices': [{'10.78.2.1': {'Port': 5001, 'commands': ['show legacy']}}, {'10.78.2.1': {'port': 5002}}, {'10.78.2.3': {}}]}
        devices = parse_devices(data)
        self.assertTrue(all('commands' not in device for device in devices.values()))
        self.assertEqual(list(devices), ['10.78.2.1:5001', '10.78.2.1:5002', '10.78.2.3'])
        self.assertEqual(devices['10.78.2.1:5001']['host'], '10.78.2.1')
        with patch('pool_manager.NetworkDevice.check', side_effect=lambda device, _: {'port': device['port']}):
            results = DevicePool(2).run(devices)
        self.assertEqual(results, {'10.78.2.1:5001': {'port': 5001}, '10.78.2.1:5002': {'port': 5002}, '10.78.2.3': {'port': 23}})
        data['devices'].append({'10.78.2.1': {'port': 5002}})
        with self.assertRaises(ValueError):
            parse_devices(data)
