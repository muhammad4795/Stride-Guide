<?php
declare(strict_types=1);
$config=require dirname(__DIR__).'/src/bootstrap.php';
require_once dirname(__DIR__).'/src/Services/RuleTestAssessment.php';
if(PHP_SAPI!=='cli'||$config['DB_NAME']!=='fyp2_adaptive_dev'||$config['APP_ORIGIN']!=='http://127.0.0.1:8085')exit(1);
$db=Database::connect($config);$created=[];$passed=0;
function check(bool $yes,string $label):void{global $passed;if(!$yes)throw new RuntimeException($label);$passed++;echo "PASS $label\n";}
function client():CurlHandle{$c=curl_init();curl_setopt($c,CURLOPT_COOKIEFILE,'');return $c;}
function req(CurlHandle $c,string $method,string $path,?array $body=null,?string $csrf=null):array{
    curl_setopt_array($c,[CURLOPT_URL=>'http://127.0.0.1:8085'.$path,CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>20,
        CURLOPT_HTTPHEADER=>array_values(array_filter(['Content-Type: application/json',$csrf===null?null:'X-CSRF-Token: '.$csrf])),CURLOPT_POSTFIELDS=>$body===null?null:json_encode($body,JSON_THROW_ON_ERROR)]);
    curl_setopt($c,CURLOPT_CUSTOMREQUEST,$method);$raw=curl_exec($c);if($raw===false)throw new RuntimeException('HTTP unavailable');
    return ['status'=>(int)curl_getinfo($c,CURLINFO_HTTP_CODE),'body'=>json_decode($raw,true)];
}
function account(CurlHandle $c):array{
    global $created;
    $csrf=req($c,'GET','/api/auth/csrf')['body']['data']['csrf_token'];
    $r=req($c,'POST','/api/auth/register',['email'=>'rule-v04-'.bin2hex(random_bytes(10)).'@example.invalid','password'=>'Fixture-Only-Password-42!','display_name'=>'Temporary rule test'],$csrf);
    if($r['status']!==201)throw new RuntimeException('Fixture registration failed');
    $u=$r['body']['data']['user']['id'];$created[]=$u;return [$u,$r['body']['data']['csrf_token']];
}
$tables=['users','workouts','condition_assessments','polar_connections','polar_imports'];$before=[];
foreach($tables as $table)$before[$table]=$db->query("SELECT * FROM $table ORDER BY ".($table==='polar_connections'?'user_id':'id'))->fetchAll();
try{
    $a=client();$b=client();$anon=client();[$ua,$ta]=account($a);[$ub,$tb]=account($b);
    $q=$db->prepare("INSERT INTO workouts(user_id,source,sport_type,started_at,duration_seconds,exercise_intensity,review_status,confirmed_at) VALUES(?,'polar','RUNNING',?,1320.125,'Medium','confirmed',NOW())");
    $q->execute([$ua,date('Y-m-d H:i:s',time()-86400)]);$id=$db->lastInsertId();
    $body=['workout_id'=>$id,'expected_revision'=>1,'expected_owner'=>$ua,'sleep_hours'=>8,'stress_level'=>2,'condition_mode'=>'hypothetical','context_confirmed'=>true];
    $contextPath='/api/rule-test?assessment_context=1&workout_id='.$id.'&expected_revision=1';
    check(req($anon,'GET','/api/rule-test')['status']===401,'anonymous list blocked');
    check(req($anon,'POST','/api/rule-test',$body)['status']===401,'anonymous evaluation blocked');
    check(req($a,'POST','/api/rule-test',$body)['status']===403,'CSRF required');
    check(req($b,'GET',$contextPath)['status']===404,'cross-owner context blocked');
    check(req($b,'POST','/api/rule-test',array_replace($body,['expected_owner'=>$ub]),$tb)['status']===404,'cross-owner evaluation blocked');
    check(req($a,'POST','/api/rule-test',array_replace($body,['expected_owner'=>$ub]),$ta)['status']===409,'account mismatch blocked');
    check(req($a,'POST','/api/rule-test',array_replace($body,['expected_revision'=>0]),$ta)['body']['error']['code']==='stale_record','stale revision blocked');
    $context=req($a,'GET',$contextPath);check($context['status']===200,'reference cutoff issued');$body['assessment_token']=$context['body']['data']['assessment_token'];
    check(req($a,'POST','/api/rule-test',array_replace($body,['sleep_hours'=>null]),$ta)['body']['error']['code']==='missing_information','missing condition distinct');
    check(req($a,'POST','/api/rule-test',array_replace($body,['stress_level'=>2.5]),$ta)['body']['error']['code']==='invalid_information','invalid condition distinct');
    $r=req($a,'POST','/api/rule-test',$body,$ta);check($r['status']===200&&$r['body']['data']['rule']==='H7'&&$r['body']['data']['optional_context']['average_heart_rate_bpm']===null,'authenticated rule with missing optional HR');
    check($r['body']['data']['comparison']['duration_seconds']===1320.125&&!$r['body']['data']['readiness_established'],'exact comparison and no readiness');
    check(req($a,'POST','/api/rule-test',$body,$ta)['body']['error']['code']==='assessment_context_expired','cutoff replay blocked');
    $db->prepare("UPDATE workouts SET review_status='pending',confirmed_at=NULL WHERE id=? AND user_id=?")->execute([$id,$ua]);
    check(req($a,'GET',$contextPath)['body']['error']['code']==='reference_context_limitation','pending reference rejected');
    $db->prepare("UPDATE workouts SET review_status='confirmed',confirmed_at=NOW(),exercise_intensity=NULL WHERE id=? AND user_id=?")->execute([$id,$ua]);
    check(req($a,'GET',$contextPath)['body']['error']['code']==='reference_information_missing','missing saved intensity separated');
    // Exercise actual manual create/review/classification flow on disposable fixture rows.
    $uuid=bin2hex(random_bytes(16));$uuid=substr($uuid,0,8).'-'.substr($uuid,8,4).'-4'.substr($uuid,13,3).'-a'.substr($uuid,17,3).'-'.substr($uuid,20);
    $manual=req($a,'POST','/api/workouts',['client_request_id'=>$uuid,'sport_type'=>null,'started_at'=>date('Y-m-d\TH:i:s',time()-86400).'+08:00','duration_seconds'=>1320.125,'exercise_intensity'=>'Medium','session_completed'=>true],$ta);
    check($manual['status']===201&&$manual['body']['data']['record']['source']==='manual','manual source assigned by server');
    $mid=$manual['body']['data']['record']['id'];$path='/api/workouts/'.$mid;
    $confirmed=req($a,'POST',$path.'/confirm',['expected_revision'=>1],$ta);
    check($confirmed['status']===200,'legacy manual confirmation remains independent');
    $mcontext='/api/rule-test?assessment_context=1&workout_id='.$mid.'&expected_revision=';
    check(req($a,'GET',$mcontext.'2')['body']['error']['code']==='reference_activity_unclassified','null manual type requires explicit classification');
    $list=req($a,'GET','/api/rule-test')['body']['data']['items'];
    check(in_array($mid,array_column($list,'id'),true)&&in_array($id,array_column($list,'id'),true),'recommendation list includes manual and Polar records');
    $edited=req($a,'PATCH',$path,['expected_revision'=>2,'sport_type'=>'running'],$ta)['body']['data']['record'];
    check($edited['review_status']==='pending'&&$edited['exercise_intensity']===null&&$edited['revision']===3,'classification reopens review and clears stale rating');
    check(req($a,'GET',$mcontext.'2')['body']['error']['code']==='stale_record','classification invalidates old reference revision');
    check(req($a,'GET',$mcontext.'3')['body']['error']['code']==='reference_context_limitation','unconfirmed manual cannot prepare context');
    req($a,'PATCH',$path,['expected_revision'=>3,'exercise_intensity'=>'Medium','session_completed'=>true],$ta);
    req($a,'POST',$path.'/confirm',['expected_revision'=>4],$ta);
    check(req($b,'GET',$mcontext.'5')['status']===404,'manual context owner protected');
    $mbody=array_replace($body,['workout_id'=>$mid,'expected_revision'=>5]);
    check(req($b,'POST','/api/rule-test',array_replace($mbody,['expected_owner'=>$ub]),$tb)['status']===404,'manual result owner protected');
    check(req($a,'POST','/api/rule-test',$mbody)['status']===403,'manual evaluation CSRF protected');
    $mc=req($a,'GET',$mcontext.'5');check($mc['status']===200,'confirmed classified manual cutoff accepted');
    $mbody['assessment_token']=$mc['body']['data']['assessment_token'];
    $mr=req($a,'POST','/api/rule-test',$mbody,$ta);
    check($mr['status']===200&&$mr['body']['data']['rule']==='H7'&&$mr['body']['data']['reference']['source']==='manual','manual v0.4 result same rule');
    check($mr['body']['data']['comparison']['duration_seconds']===1320.125&&$mr['body']['data']['optional_context']['average_heart_rate_bpm']===null,'manual exact duration and optional HR');
    $original=req($a,'GET',$path)['body']['data']['record'];
    check($original['revision']===5&&$original['review_status']==='confirmed','evaluation does not edit manual record');
    foreach([['sport_type','CYCLING','reference_context_limitation'],['duration_seconds',0,'reference_information_missing'],['exercise_intensity',null,'reference_information_missing']] as [$column,$value,$code]){
        $db->prepare("UPDATE workouts SET $column=? WHERE id=? AND user_id=?")->execute([$value,$mid,$ua]);
        check(req($a,'GET',$mcontext.'5')['body']['error']['code']===$code,'manual guard '.$column);
        $db->prepare("UPDATE workouts SET $column=? WHERE id=? AND user_id=?")->execute([$original[$column],$mid,$ua]);
    }
    // Optional historical replay depends on records retaining their November 12 values.
    // Default regression checks use fixtures so later user edits never force data changes.
    if(in_array('--historical-examples',$argv,true)) {
    foreach(['18'=>[1680.251,143],'20'=>[2280.375,157],'21'=>[1320.125,149]] as $rid=>[$seconds,$hr]){
        $q=$db->prepare('SELECT * FROM workouts WHERE id=?');$q->execute([$rid]);$row=$q->fetch();
        check($row&&(float)$row['duration_seconds']===$seconds&&(float)$row['average_heart_rate_bpm']===(float)$hr&&$row['exercise_intensity']==='Medium','real reference matches documented example '.$rid);
        foreach([[8,2,'H7'],[8,5,'H7'],[6,5,'H3'],[8,8,'H3'],[6,8,'H2']] as [$sleep,$stress,$rule]){
            $session=[];$now=new DateTimeImmutable('now',new DateTimeZone('Asia/Kuala_Lumpur'));
            $cutoff=RuleTestAssessment::issue($row,(string)$row['user_id'],(int)$row['revision'],$session,$now);
            $out=RuleTestAssessment::evaluate(['expected_owner'=>(string)$row['user_id'],'expected_revision'=>(int)$row['revision'],'sleep_hours'=>$sleep,'stress_level'=>$stress,'condition_mode'=>'hypothetical','context_confirmed'=>true,'assessment_token'=>$cutoff['assessment_token']],$row,(string)$row['user_id'],$session,$now);
            check($out['rule']===$rule&&$out['comparison']['duration_seconds']===$seconds,'real reference '.$rid.' hypothetical '.$sleep.'/'.$stress);
        }
    }
    }
}finally{
    foreach($created as $uid){$db->prepare('DELETE FROM workouts WHERE user_id=?')->execute([$uid]);$db->prepare('DELETE FROM users WHERE id=?')->execute([$uid]);}
    foreach($before as $table=>$rows)check($rows===$db->query("SELECT * FROM $table ORDER BY ".($table==='polar_connections'?'user_id':'id'))->fetchAll(),$table.' existing contents unchanged');
}
echo "$passed HTTP fixture checks passed (historical examples only if explicitly requested). Temporary test accounts removed; no real records changed. Auto-increment gaps may remain.\n";
