"""Rack-JSON einlesen, Geräte prüfen und Ergebnisse als JSON zurückgeben."""
import json
import sys

from pool_manager import DevicePool


def parse_devices(data):
    """Übernimmt Rack-Defaults und erhält mehrere Credentials je Benutzer."""
    # Alte commands-Felder werden bewusst nicht in Geräteoptionen übernommen.
    defaults = {'port': 23, 'device_type': 'cisco_ios_telnet', **data.get('defaults', {})}
    credentials = data.get('credentials', [{'username': '', 'password': ''}])
    devices = {}
    raw_devices = data['devices']
    entries = raw_devices if isinstance(raw_devices, list) else [{host: config} for host, config in raw_devices.items()]
    for entry in entries:
        if not isinstance(entry, dict) or len(entry) != 1:
            raise ValueError('Each devices entry must contain one IP')
        host, config = next(iter(entry.items()))
        if 'port' in config and 'Port' in config:
            raise ValueError('Specify port or Port, not both')
        port = config.get('port', config.get('Port', defaults['port']))
        if type(port) is not int or not 1 <= port <= 65535:
            raise ValueError('Port must be an integer from 1 to 65535')
        key = host if port == 23 else f'[{host}]:{port}' if ':' in host else f'{host}:{port}'
        if key in devices:
            raise ValueError(f'Duplicate endpoint: {key}')
        names = config.get('credentials')
        devices[key] = {
            'host': host,
            'port': port,
            'device_type': config.get('device_type', defaults['device_type']),
            'credentials': [entry for entry in credentials if not names or entry['username'] in names],
            'enable_secrets': list(defaults.get('enable_secrets', [])),
        }
    return devices


def main():
    json.dump(DevicePool(workers=4).run(parse_devices(json.load(sys.stdin))), sys.stdout)


if __name__ == '__main__':
    main()
