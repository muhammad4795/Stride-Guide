<?php
declare(strict_types=1);
require __DIR__.'/recommendation_history.php';
$ageChecks=$checks;
foreach([0,18,130,null] as $v)ok(ProfileInput::age($v)===$v,'age integer/null boundary accepted');
foreach([-1,131,20.0,20.5,'20','',false,true,[],new stdClass()] as $v)fails(fn()=>ProfileInput::age($v),'validation_failed');
$users=new Users($db);
$snapshot=$db->query('SELECT * FROM recommendation_assessments ORDER BY id')->fetchAll();
// Review migration against existing synthetic users and verify pending-schema compatibility.
if(!str_starts_with($name,'fyp2_history_test_'))throw new RuntimeException('Isolated target required');
$db->exec('ALTER TABLE users DROP CONSTRAINT ck_users_profile_age, DROP CONSTRAINT ck_users_profile_age_confirmation, DROP COLUMN age, DROP COLUMN age_confirmed_at');
$legacyInput=['email'=>'legacy@age.invalid','password'=>'Fixture-Password-42!','display_name'=>'Legacy fixture','timezone'=>'Asia/Kuala_Lumpur'];
$legacy=$users->create(AuthInput::validate($legacyInput,true));
ok(Users::publicData($legacy)['age']===null,'registration without age works before migration');
fails(fn()=>$users->create(AuthInput::validate(array_replace($legacyInput,['email'=>'pending@age.invalid','age'=>20]),true)),'profile_migration_pending');
fails(fn()=>$users->requireAgeSchema(),'profile_migration_pending');
$beforeUsers=$db->query('SELECT * FROM users ORDER BY id')->fetchAll();
$sql=preg_replace('/^--.*$/m','',file_get_contents(dirname(__DIR__,2).'/database/migrations/006_profile_age_REVIEW.sql'));
$db->exec(trim($sql));
$afterUsers=$db->query('SELECT * FROM users ORDER BY id')->fetchAll();
foreach($afterUsers as &$u){ok($u['age']===null&&$u['age_confirmed_at']===null,'existing fixture age remains null');unset($u['age'],$u['age_confirmed_at']);}unset($u);
ok($beforeUsers===$afterUsers,'migration preserves prior user fields');
foreach(["age=131,age_confirmed_at=NOW(6)","age=20,age_confirmed_at=NULL","age=NULL,age_confirmed_at=NOW(6)"] as $set){
    try{$db->exec('UPDATE users SET '.$set.' WHERE id=1');throw new RuntimeException('Invalid DB pair accepted');}
    catch(PDOException $e){ok(($e->errorInfo[1]??0)===4025,'database age constraints reject invalid value/pair');}
}
$proc=proc_open([PHP_BINARY,'-d','display_errors=0','-d','log_errors=0','-S','127.0.0.1:8098','-t',$sandbox.'/web/public',$sandbox.'/web/public/router.php'],[0=>['file','NUL','r'],1=>['file','NUL','w'],2=>['file','NUL','w']],$pipes,$sandbox);
try{
    $client=curl_init();curl_setopt($client,CURLOPT_COOKIEFILE,'');
    for($i=0;$i<30;$i++){if(http($client,'GET','/api/auth/csrf')['status']===200)break;usleep(100000);}
    ok(http($client,'GET','/api/profile')['status']===401,'profile anonymous denied');
    $token=http($client,'GET','/api/auth/csrf')['body']['data']['csrf_token'];
    $login=http($client,'POST','/api/auth/login',['email'=>'a@history.invalid','password'=>$password],$token);$token=$login['body']['data']['csrf_token'];
    ok(http($client,'GET','/api/profile')['body']['data']['user']['age']===null,'profile initial null');
    ok(http($client,'PATCH','/api/profile',['age'=>20])['status']===403,'profile CSRF required');
    $saved=http($client,'PATCH','/api/profile',['age'=>20],$token);$profile=$saved['body']['data']['user'];
    ok($saved['status']===200&&$profile['age']===20&&str_ends_with($profile['age_confirmed_at'],'+08:00'),'profile age and server local timestamp saved');
    usleep(2000);$again=http($client,'PATCH','/api/profile',['age'=>20],$token)['body']['data']['user'];
    ok($again['age_confirmed_at']>$profile['age_confirmed_at'],'same age explicitly reconfirms timestamp');
    ok(http($client,'PATCH','/api/profile',['age'=>21],$token)['body']['data']['user']['age']===21,'profile age correction');
    ok(http($client,'PATCH','/api/profile',['age'=>'21'],$token)['status']===422,'HTTP numeric string rejected');
    curl_setopt($client,CURLOPT_POSTFIELDS,'{}');curl_exec($client);
    ok(curl_getinfo($client,CURLINFO_HTTP_CODE)===422,'profile age field required on patch');
    ok(http($client,'PATCH','/api/profile',['age'=>20,'user_id'=>'2'],$token)['status']===422,'profile owner override rejected');
    ok(http($client,'PATCH','/api/profile',['age'=>20,'age_confirmed_at'=>'2020-01-01'],$token)['status']===422,'profile client timestamp rejected');
    ok(http($client,'GET','/api/profile?user_id=2')['status']===422,'profile query owner override rejected');
    ok(http($client,'POST','/api/profile',['age'=>20],$token)['status']===405,'profile methods restricted');
    $other=curl_init();curl_setopt($other,CURLOPT_COOKIEFILE,'');$ot=http($other,'GET','/api/auth/csrf')['body']['data']['csrf_token'];
    http($other,'POST','/api/auth/login',['email'=>'b@history.invalid','password'=>$password],$ot);
    ok(http($other,'GET','/api/profile')['body']['data']['user']['age']===null,'profile account isolation');
    $cleared=http($client,'PATCH','/api/profile',['age'=>null],$token)['body']['data']['user'];
    ok($cleared['age']===null&&$cleared['age_confirmed_at']===null,'profile clear removes value and timestamp');
    ok(http($client,'GET','/api/auth/me')['body']['data']['user']['age']===null,'current user returns owner profile fields');
    foreach(['omitted'=>[],'null'=>['age'=>null],'supplied'=>['age'=>130]] as $label=>$extra){
        $reg=curl_init();curl_setopt($reg,CURLOPT_COOKIEFILE,'');$rt=http($reg,'GET','/api/auth/csrf')['body']['data']['csrf_token'];
        $response=http($reg,'POST','/api/auth/register',array_merge($legacyInput,['email'=>$label.'@age.invalid'],$extra),$rt);
        $ru=$response['body']['data']['user']??[];
        ok($response['status']===201&&array_key_exists('age',$ru)&&$ru['age']===($extra['age']??null),'registration '.$label.' age');
        ok(($ru['age_confirmed_at']!==null)===($label==='supplied'),'registration '.$label.' timestamp');
    }
    $db->exec("UPDATE users SET account_status='disabled' WHERE id=2");
    ok(http($other,'GET','/api/profile')['status']===401,'disabled owner denied');
}finally{if(is_resource($proc)){proc_terminate($proc);proc_close($proc);}}
// Fixed reference, conditions and cutoff: profile edits cannot influence rule result.
$db->exec("UPDATE workouts SET review_status='confirmed',confirmed_at=NOW(6) WHERE id=1");
$ref=$db->query('SELECT * FROM workouts WHERE id=1')->fetch();$now=new DateTimeImmutable('2026-12-07T12:00:00+08:00');$session=[];
$body=bodyFor($ref,$session,$now);$copy=$session;$baseline=RuleTestAssessment::evaluate($body,$ref,'1',$copy,$now);
foreach([0,65,130,null] as $age){$users->updateAge('1',$age);$copy=$session;ok(RuleTestAssessment::evaluate($body,$ref,'1',$copy,$now)===$baseline,'profile age leaves complete rule response unchanged');}
ok($snapshot===$db->query('SELECT * FROM recommendation_assessments ORDER BY id')->fetchAll(),'historical assessment rows unchanged after profile edits');
foreach($realBefore as $table=>$rows)ok($rows===$admin->query("SELECT * FROM fyp2_adaptive_dev.$table ORDER BY ".($table==='polar_connections'?'user_id':'id'))->fetchAll(PDO::FETCH_ASSOC),'age test actual '.$table.' unchanged');
echo ($checks-$ageChecks)." age checks passed; $checks combined checks. Isolated schema: $name\n";
