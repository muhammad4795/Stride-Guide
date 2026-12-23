<?php
declare(strict_types=1);
// Harness creates a new isolated schema. No migrations are applied to the real DB.
require __DIR__.'/recommendation_history.php';
$startChecks=$checks;$users=new Users($db);
$historyBefore=$db->query('SELECT * FROM recommendation_assessments ORDER BY id')->fetchAll();
$registration=['email'=>'name@fixture.invalid','password'=>'Fixture-Password-42!','timezone'=>'Asia/Kuala_Lumpur'];
foreach([' A ','محمد',str_repeat('é',100)] as $v){
    ok(ProfileInput::displayName($v)===AuthInput::validate($registration+['display_name'=>$v],true)['display_name'],'profile registration name validation parity');
}
foreach([null,12,true,[], '', '   ',str_repeat('é',101),"A\nB","\tName", "bad\x7f", "\xff"] as $bad){
    fails(fn()=>ProfileInput::patch(['display_name'=>$bad]),'validation_failed');
    fails(fn()=>AuthInput::validate($registration+['display_name'=>$bad],true),'validation_failed');
}
try{ProfileInput::patch(['display_name'=>'','age'=>131]);throw new RuntimeException('Accepted');}
catch(ApiError $e){ok(isset($e->fields['display_name'],$e->fields['age']),'combined validation reports both fields');}
$users->updateAge('1',25);$original=$users->byId('1');$otherBefore=$users->byId('2');
$proc=proc_open([PHP_BINARY,'-d','display_errors=0','-d','log_errors=0','-S','127.0.0.1:8098','-t',$sandbox.'/web/public',$sandbox.'/web/public/router.php'],[0=>['file','NUL','r'],1=>['file','NUL','w'],2=>['file','NUL','w']],$pipes,$sandbox);
try{
    $client=curl_init();curl_setopt($client,CURLOPT_COOKIEFILE,'');
    for($i=0;$i<30;$i++){if(http($client,'GET','/api/auth/csrf')['status']===200)break;usleep(100000);}
    ok(http($client,'PATCH','/api/profile',['display_name'=>'Other'])['status']===401,'anonymous profile write denied');
    $token=http($client,'GET','/api/auth/csrf')['body']['data']['csrf_token'];
    $login=http($client,'POST','/api/auth/login',['email'=>'a@history.invalid','password'=>$password],$token);$token=$login['body']['data']['csrf_token'];
    ok(http($client,'PATCH','/api/profile',['display_name'=>'New'])['status']===403,'name update requires CSRF');
    $r=http($client,'PATCH','/api/profile',['display_name'=>'  New name  '],$token);
    ok($r['status']===200&&$r['body']['data']['user']['display_name']==='New name','name update trimmed and returned');
    $saved=$users->byId('1');ok($saved['age']===$original['age']&&$saved['age_confirmed_at']===$original['age_confirmed_at'],'name-only preserves age and exact timestamp');
    $before=$users->byId('1');
    foreach([['display_name'=>'','age'=>30],['display_name'=>'Should not save','age'=>131],['display_name'=>'No','email'=>'new@example.com'],['display_name'=>'No','user_id'=>'2'],['display_name'=>'No','age_confirmed_at'=>'2000-01-01']] as $bad){
        ok(http($client,'PATCH','/api/profile',$bad,$token)['status']===422,'invalid combined or forbidden field rejected');
        ok($users->byId('1')===$before,'validation failure writes neither field');
    }
    curl_setopt($client,CURLOPT_POSTFIELDS,'{}');curl_exec($client);
    ok(curl_getinfo($client,CURLINFO_HTTP_CODE)===422,'empty patch rejected');
    $combined=http($client,'PATCH','/api/profile',['display_name'=>'Combined','age'=>30],$token)['body']['data']['user'];
    ok($combined['display_name']==='Combined'&&$combined['age']===30&&$combined['age_confirmed_at']!==null,'combined update saved');
    $before=$users->byId('1');
    $db->exec("CREATE TRIGGER fixture_profile_failure BEFORE UPDATE ON users FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Fixture update failure'");
    try{
        ok(http($client,'PATCH','/api/profile',['display_name'=>'Not saved','age'=>40],$token)['status']===503,'storage failure not success');
        ok($users->byId('1')===$before,'failed combined SQL leaves all user fields unchanged');
    }finally{$db->exec('DROP TRIGGER fixture_profile_failure');}
    // Deliberately ignore a successful response, then recover through GET.
    http($client,'PATCH','/api/profile',['display_name'=>'Recovered'], $token);
    $read=http($client,'GET','/api/profile')['body']['data']['user'];
    ok($read['display_name']==='Recovered'&&$read['age_confirmed_at']===$combined['age_confirmed_at'],'lost name response recoverable with unchanged age time');
    $replay=http($client,'PATCH','/api/profile',['display_name'=>'Recovered'],$token)['body']['data']['user'];
    ok($replay===$read,'name-only repeat preserves public profile');
    usleep(2000);http($client,'PATCH','/api/profile',['age'=>30],$token);
    $reconfirmed=http($client,'GET','/api/profile')['body']['data']['user'];
    ok($reconfirmed['display_name']==='Recovered'&&$reconfirmed['age_confirmed_at']>$read['age_confirmed_at'],'age-only reconfirmation preserves name refreshes timestamp');
    usleep(2000);$ageRetry=http($client,'PATCH','/api/profile',['age'=>30],$token)['body']['data']['user'];
    ok($ageRetry['age_confirmed_at']>$reconfirmed['age_confirmed_at'],'explicit age retry is a fresh confirmation not token replay');
    $clear=http($client,'PATCH','/api/profile',['display_name'=>'Cleared','age'=>null],$token)['body']['data']['user'];
    ok($clear['display_name']==='Cleared'&&$clear['age']===null&&$clear['age_confirmed_at']===null,'combined clear atomic');
    $clearAgain=http($client,'PATCH','/api/profile',['age'=>null],$token)['body']['data']['user'];
    ok($clearAgain===$clear,'clear retry preserves null state');
    ok(http($client,'GET','/api/auth/me')['body']['data']['user']===$clear,'current-user response reflects new profile');
    ok($users->byId('2')===$otherBefore,'other account full row unchanged');
    $db->exec("UPDATE users SET account_status='disabled' WHERE id=1");
    ok(http($client,'PATCH','/api/profile',['display_name'=>'No'],$token)['status']===401,'inactive user write denied');
}finally{if(is_resource($proc)){proc_terminate($proc);proc_close($proc);}}
ok($historyBefore===$db->query('SELECT * FROM recommendation_assessments ORDER BY id')->fetchAll(),'profile edits preserve assessment snapshots');
foreach($realBefore as $table=>$rows)ok($rows===$admin->query("SELECT * FROM fyp2_adaptive_dev.$table ORDER BY ".($table==='polar_connections'?'user_id':'id'))->fetchAll(PDO::FETCH_ASSOC),'profile edit real '.$table.' unchanged');
echo ($checks-$startChecks)." profile edit checks passed; $checks combined checks. Isolated schema: $name\n";
