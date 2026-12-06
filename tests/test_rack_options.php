<?php
declare(strict_types=1);
require_once __DIR__ . '/../app/Checks/Configuration.php';
require_once __DIR__ . '/../app/Checks/Execution.php';
function ensure(bool $condition, string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
$devices = [
    ['management_ip' => '10.78.1.10'],
    ['management_ip' => '10.78.1.2', 'management_port' => 5002],
    ['management_ip' => '10.78.1.2', 'management_port' => 5001],
];
$settings = rackEditableConfig(1, $devices, [['id' => 1, 'username' => 'test', 'pwd' => 'example']]);
ensure(!isset($settings['defaults']['commands']), 'Editor darf keine Befehlsliste enthalten');
ensure(array_is_list($settings['devices']), 'devices muss eine Liste sein');
ensure($settings['credentials'] === [['username' => 'test', 'password' => 'example']], 'Editor-Credentials falsch');
$normalized = rackNormalizeDeviceOptions($settings['devices']);
ensure(array_keys($normalized) === ['10.78.1.2:5001', '10.78.1.2:5002', '10.78.1.10'], 'IP-/Port-Sortierung oder Endpunkte falsch');
$all = json_decode(json_encode($settings, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
ensure(rackNormalizeDeviceOptions($all['devices']) === $normalized, 'JSON-Editor-Roundtrip fehlgeschlagen');
$single = rackEditableConfig(1, [$devices[0]], []);
ensure(rackNormalizeDeviceOptions($single['devices']) === ['10.78.1.10' => []], 'Einzelprüfung fehlgeschlagen');
$overrides = rackNormalizeDeviceOptions((object) ['10.78.1.3' => (object) ['Port' => 2323, 'commands' => ['show license']]]);
ensure($overrides['10.78.1.3:2323'] === ['port' => 2323], 'Altes Format oder Port-Alias fehlerhaft');
ensure(rackEndpointParts('[2001:db8::1]:5001') === ['2001:db8::1', 5001], 'IPv6-Endpunkt falsch');
foreach ([(object) ['10.78.1.3' => null], [['10.78.1.3' => []], ['10.78.1.3' => ['port' => 23]]], [['10.78.1.3' => ['port' => 0]]]] as $invalid) {
    $thrown = false;
    try { rackNormalizeDeviceOptions($invalid); } catch (RuntimeException $error) { $thrown = true; }
    ensure($thrown, 'Ungültiges Prüfziel muss abgelehnt werden');
}
$plans = [];
foreach ($normalized as $key => $options) $plans[] = ['ip' => $key, 'options' => $options, 'credentials' => []];
$plans[0]['options']['commands'] = ['show legacy'];
$batches = rackCheckBatches($plans, $settings['defaults'] + ['commands' => ['show legacy']]);
ensure(!isset($batches[0]['defaults']['commands']), 'Altbefehle in Batch-Defaults');
ensure(!isset(((array) $batches[0]['devices'][0])['10.78.1.2']->commands), 'Altbefehle in Batch-Geräten');
ensure(count($batches) === 1 && count($batches[0]['devices']) === 3, 'Batch verliert Endpunkte');
ensure(rackNormalizeDeviceOptions($batches[0]['devices'])['10.78.1.2:5002']['port'] === 5002, 'Port geht im Python-Batch verloren');
echo "PHP-Rack-Options-Regressionstest: OK\n";
