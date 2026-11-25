from ipaddress import ip_address


class Config:
    def __init__(self, data):
        self.data = data
        self.defaults = data["defaults"]

        # Listen statt Username-Map: mehrere Passwörter für denselben Benutzer
        # (und bewusst leere Benutzernamen) dürfen nicht verloren gehen.
        self.credentials = list(data["credentials"])

    @property
    def devices(self):
        return {
            host: self._device(host, config)
            for host, config in self.data["devices"].items()
        }

    def _device(self, host, config):
        credential_names = config.get("credentials")

        credentials = (
            [entry for entry in self.credentials if entry["username"] in credential_names]
            if credential_names
            else list(self.credentials)
        )

        return {
            "host": host,
            "port": config.get(
                "port",
                self.defaults["port"]
            ),
            "device_type": config.get(
                "device_type",
                self.defaults["device_type"],
            ),
            "commands": config.get(
                "commands",
                self.defaults["commands"],
            ),
            "credentials": credentials,
            # Separater, batchübergreifender Pool für den Cisco-Enable-Modus.
            "enable_secrets": list(self.defaults.get("enable_secrets", [])),
        }

    @staticmethod
    def ip_range(start, end):
        start = int(ip_address(start))
        end = int(ip_address(end))

        for ip in range(start, end + 1):
            yield str(ip_address(ip))