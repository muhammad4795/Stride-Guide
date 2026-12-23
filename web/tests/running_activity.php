<?php
declare(strict_types=1);
// Reuse the isolated schema/HTTP harness and its history regression suite.
// All fixture writes below target that newly created schema, never the real DB.
require __DIR__.'/recommendation_history.php';
require_once dirname(__DIR__).'/src/Services/RunningActivity.php';
$activityChecks=$checks;
$insert=$db->prepare('INSERT INTO workouts(user_id,source,sport_type,started_at,duration_seconds,review_status,confirmed_at,revision) VALUES(?,?,?,?,?,?,?,1)');
function fixture(string $date,?float $duration,string $source='manual',?string $sport='running',string $status='confirmed',int $owner=1):void{
    global $insert;
    $insert->execute([$owner,$source,$sport,$date===''?null:$date,$duration,$status,$status==='confirmed'?'2026-01-08 12:00:00':null]);
}
fixture('2025-12-31 00:00:00',100.125);
fixture('2026-01-04 23:59:59.999999',200.250,'polar','RUNNING');
fixture('2026-01-04 23:59:59.999999',200.250); // Similar manual/Polar are separate records.
fixture('2026-01-05 00:00:00',null,'polar','TRAIL_RUNNING');
fixture('2026-01-07 23:59:59.999999',0);
fixture('2025-12-30 23:59:59.999999',999);
fixture('2026-01-08 00:00:00',999);
fixture('2026-01-06 12:00:00',999,'manual','running','pending');
fixture('2026-01-06 12:00:00',999,'manual','running','rejected');
fixture('2026-01-06 12:00:00',999,'manual',null);
fixture('2026-01-06 12:00:00',999,'polar','CYCLING');
fixture('',999);
fixture('2026-01-06 12:00:00',999,'manual','running','confirmed',2);
$activity=new RunningActivity($db,'1');$range=['date_from'=>'2025-12-31','date_to'=>'2026-01-07'];$a=$activity->summary($range);
ok($a['summary']['total_runs']===5,'activity confirmed classified range count');
ok($a['summary']['total_duration_seconds']===500.625,'activity millisecond total exact');
ok($a['summary']['duration_status']==='partial'&&$a['summary']['runs_without_duration']===1,'activity missing duration not fabricated');
ok($a['summary']['sources']===['manual'=>3,'polar'=>2],'activity source counts and no guessed deduplication');
ok(count($a['items'])===5&&$a['items'][0]['run_date']==='2025-12-31'&&$a['items'][4]['run_date']==='2026-01-07','activity ordered timeline inclusive local dates');
ok(str_ends_with($a['items'][1]['started_at'],'+08:00')&&$a['items'][1]['started_at']==='2026-01-04T23:59:59.999999+08:00','activity Malaysia precision boundary');
ok(count($a['weeks'])===2&&$a['weeks'][0]['week_start']==='2025-12-29'&&$a['weeks'][0]['week_end']==='2026-01-04','activity year crossing Monday Sunday');
ok($a['weeks'][0]['total_runs']===3&&$a['weeks'][1]['total_runs']===2&&$a['weeks'][0]['total_duration_seconds']===500.625,'activity weekly counts durations');
ok($a['weeks'][0]['partial_week']&&$a['weeks'][1]['partial_week']&&$a['weeks'][0]['included_from']==='2025-12-31'&&$a['weeks'][1]['included_to']==='2026-01-07','activity partial weeks clipped explicitly');
$empty=$activity->summary(['date_from'=>'2026-01-06','date_to'=>'2026-01-06']);
ok($empty['status']==='available'&&$empty['summary']['total_runs']===0&&$empty['summary']['total_duration_seconds']==0&&$empty['items']===[],'activity zero recorded distinct from unavailable');
$missing=$activity->summary(['date_from'=>'2026-01-05','date_to'=>'2026-01-05']);
ok($missing['summary']['total_runs']===1&&$missing['summary']['total_duration_seconds']===null&&$missing['summary']['duration_status']==='unavailable','activity all duration missing is null');
$week=$activity->summary(['date_from'=>'2026-01-12','date_to'=>'2026-01-18']);
ok(count($week['weeks'])===1&&!$week['weeks'][0]['partial_week']&&$week['weeks'][0]['total_runs']===0,'activity full empty week explicitly zero');
$otherActivity=(new RunningActivity($db,'2'))->summary($range);
ok($otherActivity['summary']['total_runs']===1&&$otherActivity['summary']['total_duration_seconds']==999,'activity owner isolation');
foreach([[],['date_from'=>'2026-01-01'],['date_from'=>'2026-02-30','date_to'=>'2026-03-01'],['date_from'=>'2026-01-02','date_to'=>'2026-01-01'],['date_from'=>'2025-01-01','date_to'=>'2026-01-02'],array_merge($range,['user_id'=>'2']),['date_from'=>[],'date_to'=>'2026-01-01']] as $invalid)fails(fn()=>$activity->summary($invalid),'validation_failed');
fixture('2024-02-29 00:00:00',0.001);
fails(fn()=>$activity->summary(['date_from'=>"2026-01-01\0",'date_to'=>'2026-01-02']),'validation_failed');
foreach(['RUNNING','JOGGING','ROAD_RUNNING','TRAIL_RUNNING','TREADMILL_RUNNING','TRACK_AND_FIELD_RUNNING','ULTRARUNNING_RUNNING'] as $profile)fixture('2023-01-01 12:00:00',1,'polar',$profile);
fixture('2023-01-01 12:00:00',1,'polar','ORIENTEERING');
ok($activity->summary(['date_from'=>'2023-01-01','date_to'=>'2023-01-01'])['summary']['total_runs']===7,'activity exact existing running allowlist');
ok($activity->summary(['date_from'=>'2024-02-29','date_to'=>'2024-02-29'])['summary']['total_duration_seconds']===0.001,'activity leap day and fractional duration');
ok(count($activity->summary(['date_from'=>'2024-01-01','date_to'=>'2024-12-31'])['weeks'])===53,'activity 366 day inclusive maximum');
$proc=proc_open([PHP_BINARY,'-d','display_errors=0','-d','log_errors=0','-S','127.0.0.1:8098','-t',$sandbox.'/web/public',$sandbox.'/web/public/router.php'],[0=>['file','NUL','r'],1=>['file','NUL','w'],2=>['file','NUL','w']],$pipes,$sandbox);
try{
    $client=curl_init();curl_setopt($client,CURLOPT_COOKIEFILE,'');
    for($i=0;$i<30;$i++){if(http($client,'GET','/api/auth/csrf')['status']===200)break;usleep(100000);}
    $url='/api/running-activity?date_from=2025-12-31&date_to=2026-01-07';
    ok(http($client,'GET',$url)['status']===401,'activity HTTP authentication');
    $token=http($client,'GET','/api/auth/csrf')['body']['data']['csrf_token'];
    http($client,'POST','/api/auth/login',['email'=>'a@history.invalid','password'=>$password],$token);
    $response=http($client,'GET',$url);
    ok($response['status']===200&&$response['body']['data']['summary']['total_runs']===5,'activity HTTP response contract');
    ok(http($client,'POST',$url,[])['status']===405,'activity HTTP read only');
    ok(http($client,'GET','/api/running-activity')['status']===422,'activity HTTP required range');
    $clientB=curl_init();curl_setopt($clientB,CURLOPT_COOKIEFILE,'');$token=http($clientB,'GET','/api/auth/csrf')['body']['data']['csrf_token'];
    http($clientB,'POST','/api/auth/login',['email'=>'b@history.invalid','password'=>$password],$token);
    ok(http($clientB,'GET',$url)['body']['data']['summary']['total_runs']===1,'activity HTTP owner isolation');
    // Simulate activity data failure on the disposable database only.
    $db->exec('RENAME TABLE workouts TO fixture_workouts_unavailable');
    try{$failure=http($client,'GET',$url);ok($failure['status']===503&&!isset($failure['body']['data']),'activity unavailable never zero success');}
    finally{$db->exec('RENAME TABLE fixture_workouts_unavailable TO workouts');}
}finally{if(is_resource($proc)){proc_terminate($proc);proc_close($proc);}}
foreach($realBefore as $table=>$rows)ok($rows===$admin->query("SELECT * FROM fyp2_adaptive_dev.$table ORDER BY ".($table==='polar_connections'?'user_id':'id'))->fetchAll(PDO::FETCH_ASSOC),'activity actual '.$table.' unchanged');
echo ($checks-$activityChecks)." activity checks passed; $checks combined checks. Isolated schema: $name\n";
