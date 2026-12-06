<?php
declare(strict_types=1);
require_once __DIR__ . '/../app/Database/db_internal_api.php';
require_once __DIR__ . '/../app/Support/helpers.php';
require_once __DIR__ . '/../app/Checks/bootstrap.php';
require_once __DIR__ . '/../app/Queue/ScanQueue.php';
if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    echo "PHP Endpunkt-/Austausch-Test: übersprungen (PDO_SQLite fehlt)\n";
    exit(0);
}
function verify(bool $condition, string $message): void { if (!$condition) throw new RuntimeException($message); }
$file = tempnam(sys_get_temp_dir(), 'netlab-endpoints-'); unlink($file);
$dir = $file . '-jobs'; mkdir($dir, 0700);
try {
    $db = new DBInternalAPI($file);
    $old = (int) $db->insert('device', ['hostname'=>'Old', 'device_type'=>'Switch', 'serial_number'=>'OLD12345', 'management_ip'=>'10.78.2.1', 'management_port'=>5001, 'rack_position'=>'Rack 2 / HE 4', 'notes'=>'old note']);
    $other = (int) $db->insert('device', ['hostname'=>'Other', 'device_type'=>'Switch', 'serial_number'=>'OTHER123', 'management_ip'=>'10.78.2.1', 'management_port'=>5002, 'rack_position'=>'Rack 2 / HE 5']);
    $issue = (int) $db->insert('issue', ['device_id'=>$old,'type'=>'Original','description'=>'Old device issue']);
    $settings = ['devices'=>[['10.78.2.1'=>['Port'=>5001]],['10.78.2.1'=>['port'=>5002]],['10.78.2.3'=>[]]]];
    [$defaults,$plans,$retries,,$scanOnly] = rackExecutionPlans($db,$db->activeDevices(),$settings,false);
    verify(array_column($plans,'ip') === ['10.78.2.1:5001','10.78.2.1:5002','10.78.2.3'], 'Doppelte IP verloren');
    verify(isset($scanOnly['10.78.2.3']) && count($scanOnly) === 1, 'Neues explizites Ziel nicht als Discovery geplant');
    $queue = new ScanQueue($file,$dir);
    $job = $queue->enqueue(2,'check',$defaults,$plans,$retries,$scanOnly);
    verify(count($queue->readConfig($job)['plans']) === 3, 'Queue verliert Port');
    $res = ['status'=>'ok','cli_accessible'=>true,'issues'=>[],'evaluated_commands'=>['show version'],'metadata'=>['serial_number'=>'NEW12345','hostname'=>'New']];
    $key = '10.78.2.1:5001';
    $save = static function(array $result) use($db,$plans,$key): array { return saveRackCheckResults($db,$db->activeDevices(),[$plans[0]],[],[$key=>$result],2,[]); };
    [,,$registered] = $save($res);
    verify(count($registered)===1,'Austausch nicht als neu erkannt');
    $new = $db->all('device',['serial_number'=>'NEW12345'],1)[0];
    verify($new['id']!==$old && $new['management_port']==5001 && $new['rack_position']==='Rack 2 / HE 4' && $new['notes']===null,'Altdaten auf Ersatzgerät übertragen');
    verify($db->get('device',$old)['removed_at']!==null && $db->get('device',$old)['serial_number']==='OLD12345','Altgerät nicht archiviert');
    verify($db->get('issue',$issue)['device_id']==$old && count($db->openIssues())===0,'Historie/aktive Incidents falsch');
    verify($db->get('device',$other)['serial_number']==='OTHER123','Anderer Port verändert');
    [,,$registered] = $save($res); verify(!$registered,'Gleiche Seriennummer erneut registriert');
    $missing=$res; unset($missing['metadata']['serial_number']); $save($missing);
    verify($db->get('device',$new['id'])['removed_at']===null,'Fehlende Seriennummer löst Austausch aus');
    $duplicate=$res; $duplicate['metadata']['serial_number']='OTHER123'; [$counts,,$registered]=$save($duplicate);
    verify(!$registered && ($counts['error']??0)===1 && $db->get('device',$other)['removed_at']===null,'Aktive Seriennummer doppelt übernommen');
    $conflicts = array_filter($db->openIssues(), static fn(array $i): bool => str_contains((string) $i['source_key'], 'duplicate_serial'));
    verify(count($conflicts) === 1 && str_contains((string) array_values($conflicts)[0]['description'], 'OTHER123'), 'Ausgelesene Konflikt-Seriennummer fehlt');
    $back=$res; $back['metadata']['serial_number']='OLD12345'; $save($back);
    verify($db->get('device',$old)['removed_at']===null && $db->get('device',$new['id'])['removed_at']!==null,'Wiederkehrendes Gerät nicht reaktiviert');
    echo "PHP Endpunkt-/Austausch-Test: OK\n";
} finally { foreach(glob($dir.'/*')?:[] as $f) @unlink($f); @rmdir($dir); @unlink($file); }
