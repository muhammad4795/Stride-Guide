<?php
declare(strict_types=1);
require __DIR__.'/recommendation_history.php';
require_once dirname(__DIR__).'/src/Services/HrComparison.php';
$baseChecks=$checks;
if($db->query('SELECT DATABASE()')->fetchColumn()!==$name||!str_starts_with($name,'fyp2_history_test_'))exit(1);
$examples=[];
$add=$db->prepare("INSERT INTO workouts(user_id,source,sport_type,started_at,duration_seconds,exercise_intensity,average_heart_rate_bpm,review_status,confirmed_at) VALUES(?,?,?,?,?,?,?, ?,?)");
function runFixture($date,$bpm,$sec=2400,$type='running',$source='manual',$effort='Medium',$owner=1,$status='confirmed'){
    global $db,$add;
    $add->execute([$owner,$source,$type,$date,$sec,$effort,$bpm,$status,$status==='confirmed'?'2025-05-01':null]);
    return $db->lastInsertId();
}
$selected=runFixture('2025-04-01 18:00:00',155);
$hr=new HrComparison($db,'1');
$read=fn()=>$hr->read($selected,1);
foreach([['2024-12-31',111],['2025-04-01',112],['2025-04-02',112],['2025-01-02',null],['2025-01-02',0],
 ['2025-01-02',112,1919],['2025-01-02',112,2881],['2025-01-02',112,null],['2025-01-02',112,0],
 ['2025-01-02',112,2400,'CYCLING'],['2025-01-02',112,2400,'TREADMILL_RUNNING'],
 ['2025-01-02',112,2400,'RUNNING','polar'],['2025-01-02',112,2400,'running','manual','High'],
 ['2025-01-02',112,2400,'running','manual','Medium',2],['2025-01-02',112,2400,'running','manual','Medium',1,'pending']] as $args)runFixture(...$args);
ok($read()['state']==='no_matches','exclusions and empty prior window');
$examples['no_matches']=['data'=>$read()];
foreach([['2025-01-01',140,1920],['2025-03-31 23:59:59',145,2880],['2025-03-31 23:59:59',160,2400]] as $i=>$args){
    $prior=runFixture(...$args);$out=$read();
    ok($out['count']===$i+1&&$out['state']===($i<2?'limited':'ready'),'D-90, endpoints, same-time distinct IDs');
    if($i<2)ok($out['baseline_bpm']===null&&$out['range_bpm']===null&&$out['signed_pct']===null,'limited without aggregates');
    $examples[$out['state']]=['data'=>$out];
}
ok($out['baseline_bpm']==145&&$out['signed_bpm']==10&&round($out['signed_pct'],1)==6.9&&$out['range_bpm']==['min'=>140,'max'=>160],'median and signed positive');
$fourth=runFixture('2025-02-01',150);
ok($read()['baseline_bpm']==147.5,'even median');
foreach([147.5,140] as $bpm){
    $x=$hr->read(runFixture('2025-04-01',$bpm),1);
    ok($x['signed_bpm']==$bpm-147.5&&$x['signed_pct']==100*($bpm-147.5)/147.5,'zero or negative');
}
foreach([[null,2400,'Medium','missing_hr'],[0,2400,'Medium','missing_hr'],[150,0,'Medium','insufficient_reference'],[150,2400,null,'insufficient_reference'],[150,null,'Medium','insufficient_reference']] as [$bpm,$duration,$effort,$state]){
    $x=$hr->read(runFixture('2025-04-01',$bpm,$duration,'running','manual',$effort),1);
    ok($x['state']===$state&&$x['count']===null,'missing or invalid context');
    $examples[$state]=['data'=>$x];
}
$db->exec("UPDATE workouts SET revision=2,confirmed_at=NULL,review_status='pending' WHERE id=$fourth");
ok($read()['count']===3,'reopened record excluded');
fails(fn()=>$hr->read($fourth,2),'reference_context_limitation');
fails(fn()=>$hr->read($selected,2),'stale_record');
fails(fn()=>(new HrComparison($db,'2'))->read($selected,1),'not_found');
$polar=runFixture('2025-04-01',150,2400,'TREADMILL_RUNNING','polar');
runFixture('2025-03-01',145,2400,'ROAD_RUNNING','polar');
runFixture('2025-03-01',145,2400,'TREADMILL_RUNNING','polar');
ok($hr->read($polar,1)['count']===1,'exact known subtype');
$rec=new Records($db,'1',true);
$now=new DateTimeImmutable();$session=[];
$body=bodyFor($rec->find($selected),$session,$now,6.99,5);
$callCount=0;
$spy=new Direction(true,function($p)use(&$callCount,$db){
    $callCount++;
    ok(!$db->inTransaction()&&array_keys($p)===['schema','model_id','policy','hours_sleep','stress_level','intensity'],'no write locks, minimal RF payload');
    return Direction::request($p);
},$sandbox.'/spy.lock',false);
$service=new RecommendationHistory($db,'1',$spy);
$real=$service->assess($body,$session);
ok($real['decision']['source']==='rf_flags'&&$real['direction']==='Reduce'&&$real['rule']==='H3','real authenticated worker to durable snapshot');
$rid=$real['persistence']['history_id'];
ok($service->detail($rid)==$real,'stored RF detail');
$offline=new RecommendationHistory($db,'1',new Direction(true,function()use(&$callCount){$callCount++;throw new RuntimeException('unavailable');}));
$replay=$offline->assess($body,$session);
ok($callCount===1&&$replay['persistence']['replayed']&&$replay['decision']===$real['decision'],'offline replay no worker');
$examples['replay']=['data'=>$replay];
$policy=$real;unset($policy['decision'],$policy['persistence']);
$examples['direct']=['data'=>$saved];
$examples['unknown']=['data'=>[]];
$ambiguous=new RecommendationHistory($uncertainDb,'1',$spy);
$ambBody=bodyFor($rec->find($selected),$session,$now);
try{$ambiguous->assess($ambBody,$session);throw new Exception('Expected lost acknowledgement');}
catch(RecommendationSaveFailure $e){
    $examples['unknown']=['error'=>['code'=>'recommendation_save_failed','message'=>$e->getMessage(),'fields'=>(object)[]],
        'data'=>[...$e->result,'persistence'=>$e->persistence]];
    ok($e->persistence['state']==='unknown'&&$service->assess($ambBody,$session)['persistence']['replayed'],'RF ambiguous commit recovered');
}
$callsBeforeInvalid=$callCount;
$payloads=[];
$invariant=new Direction(true,function($p)use(&$payloads){$payloads[]=$p;return Direction::request($p);},$sandbox.'/invariant.lock',false);
foreach([null,0,-1,99,220] as $value){
    $ref=$rec->find($selected);$ref['average_heart_rate_bpm']=$value;
    $temp=[];$request=bodyFor($ref,$temp,$now,6.99,5);
    $res=$invariant->apply(RuleTestAssessment::evaluate($request,$ref,'1',$temp,$now));
    foreach(['direction','rule','affected_dimensions','changes','explanation'] as $field)
        if($res[$field]!==$real[$field])throw new Exception('HR changed '.$field);
    ok($payloads[0]===end($payloads),'HR-independent worker payload and explanation');
}
$reply=Direction::CONTRACT+['direction'=>'Reduce'];
foreach(['timeout'=>null,'unavailable'=>null,'malformed'=>'{','invalid_class'=>json_encode(array_replace($reply,['direction'=>'Other'])),
 'policy'=>json_encode(array_replace($reply,['policy'=>'other'])),'model_id'=>json_encode(array_replace($reply,['model_id'=>'unknown'])),
 'schema'=>json_encode(array_replace($reply,['schema'=>'1'])),'extra'=>json_encode($reply+['other'=>true]),
 'policy_mismatch'=>json_encode(array_replace($reply,['direction'=>'Increase']))] as $reason=>$raw){
    $bad=new Direction(true,fn($p)=>$raw??throw new RuntimeException($reason),$sandbox.'/incident.lock');
    $out=$bad->apply($policy);$meta=$out['decision'];unset($out['decision']);
    ok($out===$policy&&$meta['source']==='rules_fallback'&&$meta['reason_code']===match($reason){'model_id','policy','schema'=>'contract','extra'=>'malformed',default=>$reason},'complete fallback '.$reason);
}
ok($bad->apply($policy)['decision']['reason_code']==='incident_open','mismatch stops further model calls');
ok((new Direction())->apply($policy)['decision']['source']==='rules_direct','switch off');
$body=bodyFor($rec->find($selected),$session,$now);
$otherDb=Database::connect($testConfig);
$edit=new Direction(true,function($p)use($otherDb,$selected){
    $otherDb->exec("UPDATE workouts SET revision=revision+1 WHERE id=$selected");
    return Direction::request($p);
},$sandbox.'/edit.lock');
$before=$history->listing([])['total'];
fails(fn()=>(new RecommendationHistory($db,'1',$edit))->assess($body,$session),'stale_record');
ok($history->listing([])['total']===$before,'concurrent edit discards inference');
$body=bodyFor($rec->find($selected),$session,$now);
$stale=$session;$stale['rule_test_assessment']['cutoff']='2020-01-01T00:00:00+08:00';
fails(fn()=>$service->assess($body,$stale),'assessment_context_expired');
fails(fn()=>$service->assess(array_replace($body,['stress_level'=>11]),$session),'invalid_information');
ok($callCount===$callsBeforeInvalid,'invalid attempts skipped inference');
$examples['fallback']=['data'=>$offline->assess($body,$session)];
// Create a synthetic legacy snapshot without altering any existing history.
$db->exec("INSERT INTO recommendation_assessments(user_id,reference_workout_id,reference_revision,assessment_key,request_hash,assessed_at,observed_at,policy_version,matched_rule,direction,experimental_status,affected_dimensions,explanation,result_snapshot)
 SELECT user_id,reference_workout_id,reference_revision,SHA2('legacy',256),request_hash,assessed_at,observed_at,policy_version,matched_rule,direction,experimental_status,affected_dimensions,explanation,JSON_REMOVE(result_snapshot,'$.decision') FROM recommendation_assessments WHERE id=$rid");
$legacy=$db->lastInsertId();
$examples['legacy_detail']=['data'=>$service->detail($legacy)];
ok(!isset($examples['legacy_detail']['data']['decision']),'legacy no invented source');
// Resolve worker key from the original private package without duplicating it.
$adapter=file_get_contents($root.'/web/src/Services/Direction.php');
file_put_contents($sandbox.'/web/src/Services/Direction.php',str_replace('dirname(__DIR__,3)',var_export($root,true),$adapter));
file_put_contents($sandbox.'/.env',"RF_ENABLED=true\n",FILE_APPEND);
$proc=proc_open([PHP_BINARY,'-d','display_errors=0','-d','log_errors=0','-S','127.0.0.1:8098','-t',$sandbox.'/web/public',$sandbox.'/web/public/router.php'],[0=>['file','NUL','r'],1=>['file','NUL','w'],2=>['file','NUL','w']],$pipes,$sandbox);
try{
    $client=curl_init();curl_setopt($client,CURLOPT_COOKIEFILE,'');
    for($i=0;$i<30;$i++){if(http($client,'GET','/api/auth/csrf')['status']===200)break;usleep(100000);}
    $path="/api/workouts/$selected/hr-comparison?revision=2";
    ok(http($client,'GET',$path)['status']===401,'anonymous HR denied');
    $csrf=http($client,'GET','/api/auth/csrf')['body']['data']['csrf_token'];
    $csrf=http($client,'POST','/api/auth/login',['email'=>'a@history.invalid','password'=>$password],$csrf)['body']['data']['csrf_token'];
    $before=$history->listing([])['total'];
    $view=http($client,'GET',$path);
    ok($view['status']===200&&$view['body']['data']['baseline_bpm']==145&&$before===$history->listing([])['total'],'HTTP comparison creates no history');
    ok(http($client,'GET',$path.'&owner=2')['status']===422,'untrusted fields rejected');
    ok(http($client,'GET','/api/workouts/2/hr-comparison?revision=1')['status']===404,'other account hidden');
    $ctx=http($client,'GET',"/api/rule-test?assessment_context=1&workout_id=$polar&expected_revision=1")['body']['data'];
    $post=['expected_owner'=>'1','workout_id'=>$polar,'expected_revision'=>1,'condition_mode'=>'hypothetical','context_confirmed'=>true,'assessment_token'=>$ctx['assessment_token'],'sleep_hours'=>7,'stress_level'=>5];
    $examples['validation']=http($client,'POST','/api/rule-test',array_replace($post,['sleep_hours'=>null]),$csrf)['body'];
    ok($examples['validation']['error']['code']==='missing_information','HTTP validation');
    $db->exec("CREATE TRIGGER fixture_failed BEFORE INSERT ON recommendation_assessments FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture'");
    try{$examples['save_error']=http($client,'POST','/api/rule-test',$post,$csrf)['body'];}
    finally{$db->exec('DROP TRIGGER fixture_failed');}
    ok($examples['save_error']['data']['persistence']['state']==='unsaved','RF save failure');
    $examples['success']=http($client,'POST','/api/rule-test',$post,$csrf)['body'];
    ok($examples['success']['data']['decision']['source']==='rf_flags'&&$examples['success']['data']['rule']==='H7','HTTP Polar hypothetical retry real RF');
    $newId=$examples['success']['data']['persistence']['history_id'];
    $again=http($client,'POST','/api/rule-test',$post,$csrf)['body']['data'];
    ok($again['persistence']['replayed']&&$again['persistence']['history_id']===$newId,'HTTP replay');
    if(in_array('--stop-worker',$argv,true)){
        passthru('pwsh.exe -NoProfile -File ml/deployment/flags_rf_v1/stop.ps1',$status);
        if($status!==0)throw new Exception('Worker stop failed');
        $client=curl_init();curl_setopt($client,CURLOPT_COOKIEFILE,'');
        $csrf=http($client,'GET','/api/auth/csrf')['body']['data']['csrf_token'];
        $csrf=http($client,'POST','/api/auth/login',['email'=>'a@history.invalid','password'=>$password],$csrf)['body']['data']['csrf_token'];
        $reloaded=http($client,'POST','/api/rule-test',$post,$csrf)['body']['data'];
        ok($reloaded['persistence']['replayed']&&$reloaded['decision']['source']==='rf_flags','offline re-login replay');
        $post['assessment_token']=http($client,'GET',"/api/rule-test?assessment_context=1&workout_id=$polar&expected_revision=1")['body']['data']['assessment_token'];
        $examples['fallback']=http($client,'POST','/api/rule-test',$post,$csrf)['body'];
        $failure=$examples['fallback']['data']['decision'];
        ok($failure['source']==='rules_fallback'&&in_array($failure['reason_code'],['timeout','unavailable'],true),'worker stopped fallback '.$failure['reason_code']);
    }
    $db->exec('RENAME TABLE workouts TO fixture_outage');
    try{
        $db->exec("CREATE VIEW workouts AS SELECT * FROM fixture_outage UNION ALL SELECT * FROM fixture_outage WHERE id=$prior");
        try{ok($hr->read($selected,2)['count']===3,'duplicate prior ID once');}
        finally{$db->exec('DROP VIEW workouts');}
    }catch(Throwable $e){$db->exec('RENAME TABLE fixture_outage TO workouts');throw $e;}
    try{ok(http($client,'GET',$path)['status']===503,'comparison outage is not zero');}
    finally{$db->exec('RENAME TABLE fixture_outage TO workouts');}
    ok(http($client,'GET','/api/recommendation-history/'.$newId)['body']==$examples['success'],'saved history independent of comparison');
}finally{proc_terminate($proc);proc_close($proc);}
$json=json_encode($examples,JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES);
ok(!str_contains($json,'assessment_token')&&!str_contains($json,trim(file_get_contents($root.'/ml/deployment/flags_rf_v1/.venv/worker.key'))),'fixtures omit secrets');
file_put_contents($root.'/docs/OPTION2_BACKEND_EXAMPLES.json',$json."\n");
foreach($realBefore as $table=>$rows)ok($rows===$admin->query("SELECT * FROM fyp2_adaptive_dev.$table ORDER BY ".($table==='polar_connections'?'user_id':'id'))->fetchAll(PDO::FETCH_ASSOC),'actual '.$table.' unchanged');
echo ($checks-$baseChecks)." option2 checks, $checks total, $name, max snapshot bytes ".$db->query('SELECT MAX(OCTET_LENGTH(result_snapshot)) FROM recommendation_assessments')->fetchColumn()."\n";
