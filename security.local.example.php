<?php
declare(strict_types=1);
// Bei Bedarf als security.local.php im Projektstamm speichern (nicht in public/).
return [
    // Erst aktivieren, wenn die Weboberfläche über HTTPS erreichbar ist.
    'require_https' => false,
    // Nur tatsächlich zum Schullabor gehörende Management-Netze eintragen.
    'allowed_networks' => ['10.78.1.0/24', '10.78.2.0/24', '10.78.3.0/24'],
];
