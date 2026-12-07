<?php
declare(strict_types=1);
require_once __DIR__ . '/../app/Support/helpers.php';
require_once __DIR__ . '/../app/Checks/Configuration.php';
require_once __DIR__ . '/../app/Checks/Execution.php';
require_once __DIR__ . '/../app/Support/LoginRateLimit.php';
function expectSecurity(bool $value, string $label): void {
    if (!$value) throw new RuntimeException($label);
}
function expectRejected(callable $fn, string $label): void {
    try { $fn(); } catch (RuntimeException $e) { return; }
    throw new RuntimeException($label);
}
// Tests assume the shipped default policy; do not overwrite local configuration.
if (!is_file(dirname(__DIR__) . '/security.local.php')) {
    foreach (['10.78.1.1','10.78.2.254','10.78.3.15'] as $ip) expectSecurity(netlabIpAllowed($ip), 'Lab IP rejected');
    foreach (['127.0.0.1','169.254.169.254','10.78.4.1','8.8.8.8','::1','::ffff:10.78.1.1','example.org'] as $ip) expectSecurity(!netlabIpAllowed($ip), 'External IP accepted');
    expectSecurity(count(rackDiscoveryTargets(['ranges'=>[['start'=>'10.78.1.1','end'=>'10.78.1.3']]])) === 3, 'Discovery');
    expectRejected(fn()=>rackDiscoveryTargets(['ranges'=>[['start'=>'10.78.4.1','end'=>'10.78.4.3']]]), 'External discovery accepted');
    expectRejected(fn()=>rackProbeUnknownIps(['127.0.0.1'=>23]), 'External probe accepted');
    expectRejected(fn()=>executeRackCheck(['devices'=>[['127.0.0.1'=>['port'=>23]]]]), 'External execution accepted');
    $settings = rackEditableConfig(1, [], [['username'=>'cisco','pwd'=>'cisco']]);
    expectSecurity($settings['defaults']['port'] === 23 && $settings['defaults']['device_type'] === 'cisco_ios_telnet', 'Telnet changed');
    expectSecurity($settings['credentials'][0]['password'] === 'cisco', 'Device password changed');
}
expectRejected(fn()=>netlabParseCidr('0.0.0.0/0'), 'Unrestricted IPv4 policy');
expectSecurity(h('<script>') === '&lt;script&gt;' && h(['unexpected']) === '', 'HTML output');
$now = 200000;
$account = ['username'=>'admin','role'=>'admin','password_hash'=>'original-hash'];
$session = ['user'=>'admin','role'=>'admin','auth_at'=>$now-1000,'last_activity'=>$now-10,'auth_fingerprint'=>netlabSessionFingerprint($account['password_hash'])];
expectSecurity(netlabSessionValid($session, $account, $now), 'Valid session rejected');
expectSecurity(!netlabSessionValid($session, null, $now), 'Deleted account accepted');
expectSecurity(!netlabSessionValid($session, array_replace($account,['role'=>'viewer']), $now), 'Stale role accepted');
expectSecurity(!netlabSessionValid($session, array_replace($account,['password_hash'=>'changed']), $now), 'Old password session accepted');
expectSecurity(!netlabSessionValid(array_replace($session,['auth_at'=>$now-4000,'last_activity'=>$now-1800]), $account, $now), 'Idle session accepted');
expectSecurity(!netlabSessionValid(array_replace($session,['auth_at'=>$now-43200]), $account, $now), 'Over-age session accepted');
$_SERVER = ['REQUEST_METHOD'=>'GET','SCRIPT_FILENAME'=>'/public/scan_status.php'];
expectSecurity(netlabBackgroundRequest(), 'Queue polling is activity');
$_SERVER = ['REQUEST_METHOD'=>'GET','SCRIPT_FILENAME'=>'/public/index.php','HTTP_X_NETLAB_BACKGROUND'=>'1'];
expectSecurity(netlabBackgroundRequest(), 'Inventory polling is activity');
$_SERVER = ['REQUEST_METHOD'=>'POST','HTTP_X_NETLAB_BACKGROUND'=>'1'];
expectSecurity(!netlabBackgroundRequest(), 'POST considered background');
$_SERVER = ['HTTP_X_FORWARDED_PROTO'=>'https'];
expectSecurity(!netlabIsHttps(), 'Untrusted forwarded HTTPS accepted');
$_SERVER['HTTPS'] = 'on';
expectSecurity(netlabIsHttps(), 'Server TLS not recognized');
echo "PHP Sicherheitsrichtlinie, Session, HTML und Scan-Grenzen: OK\n";
if (!extension_loaded('pdo_sqlite')) {
    echo "SKIP: Rate-Limit-Integration (pdo_sqlite fehlt)\n";
    exit(0);
}
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec('CREATE TABLE login_attempt (bucket TEXT NOT NULL, attempted_at INTEGER NOT NULL)');
$limiter = new LoginRateLimit($db);
for ($i=0; $i<5; ++$i) expectSecurity($limiter->reserve('10.78.1.50','admin',$now) === 0, 'Early throttling');
expectSecurity($limiter->reserve('10.78.1.50','ADMIN',$now) === 300, 'Sixth attempt not throttled');
expectSecurity($limiter->reserve('10.78.1.51','admin',$now) === 0, 'Other IP throttled');
expectSecurity($limiter->reserve('10.78.1.50','admin',$now+300) === 0, 'Expired attempts not cleaned');
$limiter->success('10.78.1.50','admin');
for ($i=0; $i<5; ++$i) expectSecurity($limiter->reserve('10.78.1.50','admin',$now+300) === 0, 'Pair reset failed');
for ($i=0; $i<34; ++$i) expectSecurity($limiter->reserve('10.78.1.50','u'.$i,$now+300) === 0, 'Early IP throttling');
expectSecurity($limiter->reserve('10.78.1.50','other',$now+300) === 300, 'IP limit not enforced');
echo "PHP SQLite Login-Rate-Limit: OK\n";
