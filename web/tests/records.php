<?php
declare(strict_types=1);
$config=require dirname(__DIR__).'/src/bootstrap.php';
if(PHP_SAPI!=='cli'||$config['DB_NAME']!=='fyp2_adaptive_dev'||$config['APP_ORIGIN']!=='http://127.0.0.1:8085') exit(1);
$db=Database::connect($config); $base=$config['APP_ORIGIN']; $passed=0; $emails=[];
function ok(bool $yes,string $name): void { global $passed; if(!$yes) throw new RuntimeException($name); $passed++; echo "PASS $name\n"; }
function uuid(): string { $s=bin2hex(random_bytes(16)); return substr($s,0,8).'-'.substr($s,8,4).'-4'.substr($s,13,3).'-a'.substr($s,17,3).'-'.substr($s,20); }
function client(): CurlHandle { $c=curl_init(); curl_setopt($c,CURLOPT_COOKIEFILE,''); return $c; }
function req(CurlHandle $c,string $method,string $path,?array $body=null,?string $token=null): array {
    global $base;
    curl_setopt_array($c,[CURLOPT_URL=>$base.$path,CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>10,
        CURLOPT_HTTPHEADER=>array_filter(['Content-Type: application/json',$token===null?null:'X-CSRF-Token: '.$token]),
        CURLOPT_POSTFIELDS=>$body===null?null:json_encode((object)$body,JSON_THROW_ON_ERROR)]);
    curl_setopt($c,CURLOPT_CUSTOMREQUEST,$method); $raw=curl_exec($c);
    if($raw===false) throw new RuntimeException(curl_error($c));
    return ['status'=>curl_getinfo($c,CURLINFO_HTTP_CODE),'body'=>json_decode($raw,true)];
}
function account(CurlHandle $c): array {
    global $emails;
    $t=req($c,'GET','/api/auth/csrf')['body']['data']['csrf_token'];
    $email='records-'.bin2hex(random_bytes(8)).'@example.test'; $emails[]=$email;
    $r=req($c,'POST','/api/auth/register',['email'=>$email,'password'=>'Records-Only-Test-42!','display_name'=>'Records test'],$t);
    if($r['status']!==201) throw new RuntimeException('Fixture registration failed: '.$r['status']);
    return [$r['body']['data']['csrf_token'],$r['body']['data']['user']['id']];
}
$a=client();$b=client();$anon=client();
try {
    [$ta,$ua]=account($a); [$tb,$ub]=account($b);
    ok(req($anon,'GET','/api/workouts')['status']===401,'anonymous access denied');
    ok(req($a,'POST','/api/workouts',['client_request_id'=>uuid()])['status']===403,'record writes require CSRF');
    $payload=['client_request_id'=>uuid()];
    $r=req($a,'POST','/api/workouts',$payload,$ta); $w=$r['body']['data']['record']; $wid=$w['id'];
    ok($r['status']===201&&$w['review_status']==='pending'&&$w['exercise_intensity']===null,'empty nullable workout draft');
    ok($w['prediction_available']===false&&is_string($wid)&&is_int($w['revision']),'typed IDs revisions and no prediction');
    ok(str_ends_with($w['created_at'],'+08:00'),'explicit Malaysia timestamps');
    $r=req($a,'POST','/api/workouts',$payload,$ta);
    ok($r['status']===200&&$r['body']['data']['record']['id']===$wid&&$r['body']['data']['replayed'],'create retry does not duplicate');
    ok(req($a,'POST','/api/workouts',$payload+['sport_type'=>'Running'],$ta)['status']===409,'request ID reuse with changed body rejected');
    ok(req($b,'GET',"/api/workouts/$wid")['status']===404,'cross-owner read denied');
    ok(req($b,'PATCH',"/api/workouts/$wid",['expected_revision'=>1,'sport_type'=>'Running'],$tb)['status']===404,'cross-owner edit denied');
    ok(req($b,'POST',"/api/workouts/$wid/confirm",['expected_revision'=>1],$tb)['status']===404,'cross-owner confirmation denied');
    ok(req($b,'GET','/api/workouts')['body']['data']['total']===0,'list scoped to owner');
    ok(req($a,'POST','/api/workouts',['client_request_id'=>uuid(),'user_id'=>$ub],$ta)['status']===422,'owner injection rejected');
    foreach(['medium',2,''] as $bad) ok(req($a,'PATCH',"/api/workouts/$wid",['expected_revision'=>1,'exercise_intensity'=>$bad],$ta)['status']===422,'invalid intensity rejected '.json_encode($bad));
    ok(req($a,'PATCH',"/api/workouts/$wid",['expected_revision'=>1,'average_heart_rate_bpm'=>'130'],$ta)['status']===422,'numeric strings rejected');
    $r=req($a,'POST',"/api/workouts/$wid/confirm",['expected_revision'=>1],$ta); $w=$r['body']['data']['record'];
    ok($r['status']===200&&$w['review_status']==='confirmed'&&$w['confirmed_at']!==null,'confirmation independent of missing conditions/intensity');
    ok(req($a,'PATCH',"/api/workouts/$wid",['expected_revision'=>1,'sport_type'=>'Running'],$ta)['status']===409,'stale edit rejected');
    $r=req($a,'PATCH',"/api/workouts/$wid",['expected_revision'=>2,'started_at'=>'2026-09-01T07:00:00+08:00','duration_seconds'=>1800,'exercise_intensity'=>'Medium','session_completed'=>true],$ta); $w=$r['body']['data']['record'];
    ok($r['status']===200&&$w['revision']===3&&$w['review_status']==='pending'&&$w['confirmed_at']===null,'edit reopens confirmed workout atomically');
    $rated=$w['intensity_rated_at'];
    ok($rated!==null&&$w['intensity_method_version']==='SG-intensity-global-3-v0.1','manual intensity provenance');
    $r=req($a,'PATCH',"/api/workouts/$wid",['expected_revision'=>3,'exercise_intensity'=>'High','session_completed'=>true],$ta); $w=$r['body']['data']['record'];
    ok($w['intensity_rated_at']===$rated,'intensity correction preserves rating time');
    $r=req($a,'PATCH',"/api/workouts/$wid",['expected_revision'=>4,'duration_seconds'=>1900],$ta); $w=$r['body']['data']['record'];
    ok($w['exercise_intensity']===null&&$w['intensity_rated_at']===null,'changed run boundary clears old rating');
    $r=req($a,'PATCH',"/api/workouts/$wid",['expected_revision'=>5,'started_at'=>$w['started_at']],$ta);
    ok($r['status']===200,'response timestamp accepted on edit');
    ok(req($a,'PATCH',"/api/workouts/$wid",['expected_revision'=>6,'exercise_intensity'=>'Low'],$ta)['status']===422,'unfinished-session rating requires acknowledgement');
    ok(req($a,'POST',"/api/workouts/$wid/reject",['expected_revision'=>6],$ta)['status']===200,'independent rejection');

    $p=['client_request_id'=>uuid(),'stress_level'=>null];
    $r=req($a,'POST','/api/condition-assessments',$p,$ta); $c=$r['body']['data']['record']; $cid=$c['id']; $cp='/api/condition-assessments/'.$cid;
    ok($r['status']===201&&$c['assessment_status']==='draft'&&$c['stress_observed_at']===null,'independent empty condition draft');
    ok(req($a,'POST','/api/condition-assessments',$p,$ta)['body']['data']['record']['id']===$cid,'condition create retry');
    foreach([0,11,2.5,'5',true] as $bad) ok(req($a,'PATCH',$cp,['expected_revision'=>1,'stress_level'=>$bad],$ta)['status']===422,'invalid stress rejected '.json_encode($bad));
    ok(req($a,'PATCH',$cp,['expected_revision'=>1,'workout_id'=>$wid],$ta)['status']===422,'no inferred or supplied workout pairing');
    ok(req($b,'GET',$cp.'/observation-context')['status']===404,'cross-owner observation context denied');
    ok(req($a,'POST',$cp.'/finalize',['expected_revision'=>1,'stress_level'=>5],$ta)['status']===409,'stress needs authoritative observation context');
    $r=req($a,'PATCH',$cp,['expected_revision'=>1,'stress_level'=>5],$ta);$c=$r['body']['data']['record'];
    ok($c['stress_observed_at']===null&&$c['assessment_status']==='draft','saving answer is not observation finalization');
    $ctx=req($a,'GET',$cp.'/observation-context')['body']['data'];
    $r=req($a,'POST',$cp.'/finalize',['expected_revision'=>2,'stress_level'=>5,'observation_token'=>$ctx['observation_token']],$ta);$c=$r['body']['data']['record'];
    ok($r['status']===200&&$c['assessment_status']==='recorded'&&$c['stress_method_version']==='SG-stress-today-so-far-v0.1','recorded stress with version');
    $cutoff=$c['stress_observed_at'];$recorded=$c['recorded_at'];
    ok(substr($cutoff,0,19)===substr($ctx['stress_observed_at'],0,19),'accepted cutoff preserved rather than save time');
    ok(req($a,'PATCH',$cp,['expected_revision'=>3,'stress_level'=>6],$ta)['status']===422,'recorded edit requires correction acknowledgement');
    $r=req($a,'PATCH',$cp,['expected_revision'=>3,'stress_level'=>6,'correction'=>true],$ta);$c=$r['body']['data']['record'];
    ok($c['stress_observed_at']===$cutoff&&$c['recorded_at']===$recorded,'correction preserves observation and entry time');
    ok(req($a,'GET',$cp.'/observation-context')['status']===409,'new observation needs new assessment');
    ok(req($a,'PATCH',$cp,['expected_revision'=>4,'stress_observed_at'=>'2000-01-01T00:00:00+08:00'], $ta)['status']===422,'client cannot forge observation timestamp');
    ok(req($a,'GET','/api/condition-assessments?limit=1')['body']['data']['total']===1,'resumable independent list');
    ok(req($a,'GET','/api/workouts?limit=101')['status']===422,'bounded pagination');
    $before=req($a,'GET',$cp)['body']['data']['record'];
    ok(req($a,'PATCH',$cp,['expected_revision'=>4,'sleep_hours'=>7,'stress_level'=>11,'correction'=>true],$ta)['status']===422,'mixed valid/invalid edit rejected');
    ok(req($a,'GET',$cp)['body']['data']['record']===$before,'failed edit changes no saved values or revision');
    $r=req($a,'POST','/api/condition-assessments',['client_request_id'=>uuid(),'sleep_hours'=>7],$ta);$sleep=$r['body']['data']['record'];
    $r=req($a,'POST','/api/condition-assessments/'.$sleep['id'].'/finalize',['expected_revision'=>1,'stress_level'=>null],$ta);
    ok($r['status']===200&&$r['body']['data']['record']['stress_observed_at']===null,'sleep-only record keeps stress missing');
    ok(req($a,'PATCH','/api/condition-assessments/'.$sleep['id'],['expected_revision'=>2,'stress_level'=>5,'correction'=>true],$ta)['status']===422,'cannot attach new stress to older sleep-only observation');
    ok(req($a,'GET','/api/condition-assessments')['body']['data']['total']===2,'multiple independent same-day assessments');
    foreach([['UPDATE condition_assessments SET stress_level=11 WHERE id=?',$cid],['UPDATE workouts SET exercise_intensity=\'medium\' WHERE id=?',$wid]] as [$sql,$id]) {
        try {$q=$db->prepare($sql);$q->execute([$id]);throw new RuntimeException('Invalid SQL value accepted');}
        catch(PDOException $e){ok((int)$e->errorInfo[1]===4025,'database candidate-value CHECK');}
    }
    // Deterministic clock-boundary check without changing system clock or waiting overnight.
    $_SESSION=['stress_contexts'=>['test'=>['user'=>'1','id'=>'2','revision'=>1,'cutoff'=>'2026-09-17 23:59:59']]];
    try { ObservationContext::validate('test','1','2',1,new DateTimeImmutable('2026-09-18 00:00:00')); throw new RuntimeException('Midnight accepted'); }
    catch(ApiError $e) { ok($e->status===409,'Malaysia midnight requires reconfirmation'); }
    try { ObservationContext::validate('test','1','2',2,new DateTimeImmutable('2026-09-17 23:59:59')); throw new RuntimeException('Stale context accepted'); }
    catch(ApiError $e) { ok($e->status===409,'context bound to revision'); }
} finally {
    foreach($emails as $email) {
        $q=$db->prepare('SELECT id FROM users WHERE email=?');$q->execute([$email]);$id=$q->fetchColumn();if(!$id)continue;
        foreach(['workouts','condition_assessments'] as $table){$q=$db->prepare("DELETE FROM $table WHERE user_id=?");$q->execute([$id]);}
        $q=$db->prepare('DELETE FROM users WHERE id=?');$q->execute([$id]);
    }
}
echo "$passed recording checks passed; only test-owned records removed.\n";
