"""Begrenzt parallele Geräteprüfungen und isoliert unerwartete Fehler."""
from concurrent.futures import ThreadPoolExecutor, as_completed
from network_device import NetworkDevice, _log_error, _diagnostic_error
from commands import run_commands

class DevicePool:
    def __init__(self, workers: int = 4):
        self.workers = max(1, min(int(workers), 6))

    def run(self, devices: dict) -> dict:
        results = {}
        with ThreadPoolExecutor(max_workers=self.workers) as pool:
            futures = {
                pool.submit(NetworkDevice.check, device, run_commands): (host, device)
                for host, device in devices.items()
            }
            for future in as_completed(futures):
                host, device = futures[future]
                try:
                    results[host] = future.result()
                except Exception as error:
                    # Unerwartete Fehler künftig immer im gleichen strukturierten
                    # Format ausgeben, statt PHP zu einer Legacy-Meldung zu zwingen.
                    _log_error(host, "DevicePool", error, device.get("credentials", []), device.get("enable_secrets", []))
                    results[host] = {
                        "status": "error",
                        "output": "Die Geräteprüfung hat nicht funktioniert",
                        "issues": [_diagnostic_error(
                            "_transport", "python_exception",
                            "Python-Geräteprüfung fehlgeschlagen", error,
                        )],
                        "evaluated_commands": [],
                        "authenticated": False,
                    }
        return results
