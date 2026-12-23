<?php
declare(strict_types=1);
// Creates an isolated MariaDB schema only. Never applies DDL to fyp2_adaptive_dev.
if(PHP_SAPI!=='cli')exit(1);
$config=require dirname(__DIR__).'/src/bootstrap.php';
require_once dirname(__DIR__).'/src/Services/RecommendationHistory.php';
$name='fyp2_history_test_'.date('Ymd_His').'_'.bin2hex(random_bytes(3));
$admin=new PDO('mysql:host=127.0.0.1;port=3308;charset=utf8mb4','root',getenv('FYP_SETUP_ROOT_PASSWORD')?:'',[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
if(!str_starts_with($admin->query('SELECT VERSION()')->fetchColumn(),'10.4.32-MariaDB'))throw new RuntimeException('Review engine first');
$existing=$admin->query('SHOW DATABASES')->fetchAll(PDO::FETCH_COLUMN);
$realBefore=[];
$realTables=$admin->query('SHOW TABLES FROM fyp2_adaptive_dev')->fetchAll(PDO::FETCH_COLUMN);
foreach($realTables as $table)$realBefore[$table]=$admin->query("SELECT * FROM fyp2_adaptive_dev.$table ORDER BY ".($table==='polar_connections'?'user_id':'id'))->fetchAll(PDO::FETCH_ASSOC);
$admin->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$testConfig=$config;$testConfig['DB_NAME']=$name;$testConfig['DB_USER']='root';$testConfig['DB_PASSWORD']=getenv('FYP_SETUP_ROOT_PASSWORD')?:'';
$testConfig['APP_ORIGIN']='http://127.0.0.1:8098';$testConfig['RECOMMENDATION_HISTORY_ENABLED']='true';$testConfig['POLAR_ENABLED']='false';
$db=Database::connect($testConfig);
foreach(glob(dirname(__DIR__,2).'/database/migrations/*.sql') as $file){
    $sql=preg_replace('/^--.*$/m','',file_get_contents($file));
    foreach(explode(';',$sql) as $statement)if(trim($statement)!=='')$db->exec($statement);
}
$checks=0;
function ok(bool $test,string $label):void{global $checks;if(!$test)throw new RuntimeException($label);$checks++;echo "PASS $label\n";}
function fails(callable $fn,string $code):void{try{$fn();}catch(ApiError $e){ok($e->errorCode===$code,'reject '.$code);return;}throw new RuntimeException('Expected '.$code);}
$password='History-Fixture-Only-42!';
$q=$db->prepare('INSERT INTO users(email,password_hash,display_name) VALUES(?,?,?)');
foreach(['a','b'] as $who)$q->execute([$who.'@history.invalid',password_hash($password,PASSWORD_DEFAULT),'Isolated fixture']);
$db->exec("INSERT INTO workouts(user_id,source,sport_type,started_at,duration_seconds,exercise_intensity,review_status,confirmed_at,revision) VALUES(1,'manual','running','2026-11-01 07:00:00',1320.125,'Medium','confirmed','2026-11-01 09:00:00',1),(2,'polar','RUNNING','2026-11-01 07:00:00',1680.251,'Low','confirmed','2026-11-01 09:00:00',1)");
$row=fn()=>$db->query('SELECT * FROM workouts WHERE id=1')->fetch();$history=new RecommendationHistory($db,'1');
function bodyFor(array $row,array &$session,DateTimeImmutable $now,float $sleep=8,int $stress=2):array{
    $c=RuleTestAssessment::issue($row,(string)$row['user_id'],(int)$row['revision'],$session,$now);
    return ['workout_id'=>(string)$row['id'],'expected_owner'=>(string)$row['user_id'],'expected_revision'=>(int)$row['revision'],'sleep_hours'=>$sleep,'stress_level'=>$stress,'condition_mode'=>'current','context_confirmed'=>true,'assessment_token'=>$c['assessment_token']];
}
$now=new DateTimeImmutable('2026-11-19T23:59:59+08:00');$session=[];$body=bodyFor($row(),$session,$now);
$saved=$history->assess($body,$session,$now);$id=$saved['persistence']['history_id'];
ok($saved['persistence']['saved']&&$saved['rule']==='H7','successful durable assessment');
ok(!isset($session['rule_test_assessment']),'cutoff consumed after commit');
ok($saved['reference']['duration_seconds']===1320.125&&$saved['optional_context']['average_heart_rate_bpm']===null,'exact input snapshot with optional HR');
$replayed=$history->assess($body,$session,$now->modify('+1 day'));
ok($replayed['persistence']['history_id']===$id&&$replayed['persistence']['replayed'],'replay after cutoff consumption and midnight');
fails(fn()=>$history->assess(array_replace($body,['stress_level'=>8]),$session,$now),'assessment_retry_conflict');
$other=new RecommendationHistory($db,'2');fails(fn()=>$other->detail($id),'not_found');
ok($other->listing([])['total']===0,'other owner list empty');
fails(fn()=>$other->assess($body,$session,$now),'account_changed');
$db->exec("UPDATE workouts SET duration_seconds=2000,exercise_intensity='Low',revision=2,review_status='pending',confirmed_at=NULL WHERE id=1");
ok($history->detail($id)['reference']===$saved['reference'],'history independent of edited run');
ok($history->assess($body,$session,$now)['comparison']===$saved['comparison'],'retry returns original even after edit');
try{$db->exec("UPDATE recommendation_assessments SET direction='Reduce' WHERE id=1");throw new RuntimeException('Mutable');}catch(PDOException $e){ok(($e->errorInfo[0]??'')==='45000','database immutability trigger');}
try{$db->exec('DELETE FROM workouts WHERE id=1');throw new RuntimeException('Deleted');}catch(PDOException $e){ok(($e->errorInfo[1]??0)===1451,'referenced run deletion restricted');}
$db->exec("UPDATE workouts SET review_status='confirmed',confirmed_at=NOW() WHERE id=1");
$day=$now->modify('+1 second');$newBody=bodyFor($row(),$session,$day);$new=$history->assess($newBody,$session,$day);
ok($new['rule']==='H5'&&$new['persistence']['history_id']!==$id,'deliberate new assessment distinct');
$reduceBody=bodyFor($row(),$session,$day->modify('+1 minute'),6,8);$history->assess($reduceBody,$session,$day->modify('+1 minute'));
$list=$history->listing(['date_from'=>'2026-11-20','date_to'=>'2026-11-20','limit'=>'1']);
ok($list['total']===2&&$list['summary']===['Increase'=>1,'Maintain'=>0,'Reduce'=>1]&&count($list['items'])===1,'date filtering and whole-filter summary');
$second=$history->listing(['date_from'=>'2026-11-20','date_to'=>'2026-11-20','limit'=>'1','page'=>'2']);
ok($list['items'][0]['id']!==$second['items'][0]['id'],'stable paginated rows');
ok($history->listing(['date_to'=>'2026-11-19'])['total']===1,'inclusive date and Malaysia midnight');
ok($history->listing(['page'=>'99'])['items']===[],'out of range page empty');
foreach([['page'=>'0'],['limit'=>'101'],['date_from'=>'2026-02-30'],['date_from'=>'2026-11-20','date_to'=>'2026-11-19'],['owner'=>'2']] as $bad)fails(fn()=>$history->listing($bad),'validation_failed');
$before=(int)$db->query('SELECT COUNT(*) FROM recommendation_assessments')->fetchColumn();
$invalid=bodyFor($row(),$session,$day);$invalid['sleep_hours']=null;fails(fn()=>$history->assess($invalid,$session,$day),'missing_information');
ok((int)$db->query('SELECT COUNT(*) FROM recommendation_assessments')->fetchColumn()===$before,'failed assessments not persisted');
$retry=bodyFor($row(),$session,$day);$sessionBefore=$session;
$db->exec("CREATE TRIGGER fixture_save_failure BEFORE INSERT ON recommendation_assessments FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture failure'");
try{$history->assess($retry,$session,$day);throw new RuntimeException('Expected failure');}catch(RecommendationSaveFailure $e){ok($e->persistence['state']==='unsaved'&&$e->persistence['saved']===false,'failed insert returns explicit unsaved result');}
ok($session===$sessionBefore&&(int)$db->query('SELECT COUNT(*) FROM recommendation_assessments')->fetchColumn()===$before,'rollback preserves cutoff and history count');
$db->exec('DROP TRIGGER fixture_save_failure');$retried=$history->assess($retry,$session,$day);ok($retried['persistence']['saved'],'same request saves after recovery');
class UncertainCommitPDO extends PDO {public function commit():bool{parent::commit();throw new PDOException('Fixture lost commit acknowledgement');}}
$uncertainDb=new UncertainCommitPDO('mysql:host=127.0.0.1;port=3308;dbname='.$name.';charset=utf8mb4','root',$testConfig['DB_PASSWORD'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_STRINGIFY_FETCHES=>true]);
$unknownBody=bodyFor($row(),$session,$day);$unknownHistory=new RecommendationHistory($uncertainDb,'1');
try{$unknownHistory->assess($unknownBody,$session,$day);throw new RuntimeException('Expected uncertainty');}catch(RecommendationSaveFailure $e){ok($e->persistence['state']==='unknown'&&$e->persistence['saved']===null,'uncertain commit reported honestly');}
$recovered=$history->assess($unknownBody,$session,$day);ok($recovered['persistence']['saved']&&$recovered['persistence']['replayed'],'uncertain commit resolved without duplicate');
// Isolated HTTP instance uses a copied current app and its own .env and session directory.
$root=dirname(__DIR__,2);$sandbox=$root.'/web/storage/'.$name;
foreach(['src','config'] as $folder){$from=$root.'/web/'.$folder;$to=$sandbox.'/web/'.$folder;mkdir($to,0700,true);$iterator=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($from,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::SELF_FIRST);foreach($iterator as $file){$dest=$to.'/'.substr($file->getPathname(),strlen($from)+1);if($file->isDir()){if(!is_dir($dest))mkdir($dest,0700,true);}else copy($file->getPathname(),$dest);}}
mkdir($sandbox.'/web/public',0700,true);copy($root.'/web/public/index.php',$sandbox.'/web/public/index.php');copy($root.'/web/public/router.php',$sandbox.'/web/public/router.php');
$lines=[];foreach(['APP_ORIGIN','DB_HOST','DB_PORT','DB_NAME','DB_USER','DB_PASSWORD','SESSION_SECURE','RECOMMENDATION_HISTORY_ENABLED','POLAR_ENABLED'] as $key)$lines[]=$key.'='.$testConfig[$key];file_put_contents($sandbox.'/.env',implode("\n",$lines)."\n");
$proc=proc_open([PHP_BINARY,'-d','display_errors=0','-d','log_errors=0','-S','127.0.0.1:8098','-t',$sandbox.'/web/public',$sandbox.'/web/public/router.php'],[0=>['file','NUL','r'],1=>['file','NUL','w'],2=>['file','NUL','w']],$pipes,$sandbox);
function http(CurlHandle $c,string $method,string $path,?array $body=null,?string $csrf=null):array{
    curl_setopt_array($c,[CURLOPT_URL=>'http://127.0.0.1:8098'.$path,CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>5,CURLOPT_HTTPHEADER=>array_values(array_filter(['Content-Type: application/json',$csrf===null?null:'X-CSRF-Token: '.$csrf])),CURLOPT_POSTFIELDS=>$body===null?null:json_encode($body)]);curl_setopt($c,CURLOPT_CUSTOMREQUEST,$method);$raw=curl_exec($c);return ['status'=>(int)curl_getinfo($c,CURLINFO_HTTP_CODE),'body'=>json_decode($raw?:'{}',true)];
}
try{
    $c=curl_init();curl_setopt($c,CURLOPT_COOKIEFILE,'');
    for($i=0;$i<30;$i++){if(http($c,'GET','/api/auth/csrf')['status']===200)break;usleep(100000);}
    ok(http($c,'GET','/api/recommendation-history')['status']===401,'HTTP anonymous history denied');
    $csrf=http($c,'GET','/api/auth/csrf')['body']['data']['csrf_token'];$login=http($c,'POST','/api/auth/login',['email'=>'a@history.invalid','password'=>$password],$csrf);$csrf=$login['body']['data']['csrf_token'];
    ok($login['status']===200,'isolated HTTP login');
    $ctx=http($c,'GET','/api/rule-test?assessment_context=1&workout_id=1&expected_revision=2')['body']['data'];
    $httpBody=['workout_id'=>'1','expected_revision'=>2,'expected_owner'=>'1','sleep_hours'=>8,'stress_level'=>2,'condition_mode'=>'current','assessment_token'=>$ctx['assessment_token'],'context_confirmed'=>true];
    ok(http($c,'POST','/api/rule-test',$httpBody)['status']===403,'HTTP persistence CSRF required');
    $first=http($c,'POST','/api/rule-test',$httpBody,$csrf);ok($first['status']===200&&$first['body']['data']['persistence']['saved'],'HTTP automatic persistence');
    $again=http($c,'POST','/api/rule-test',$httpBody,$csrf);ok($again['body']['data']['persistence']['replayed'],'HTTP network retry deduplicates');
    $hid=$first['body']['data']['persistence']['history_id'];ok(http($c,'GET','/api/recommendation-history/'.$hid)['status']===200,'HTTP detail');
    ok(http($c,'GET','/api/recommendation-history?limit=1')['body']['data']['total']>=1,'HTTP listing summary');
    ok(http($c,'POST','/api/recommendation-history',[],$csrf)['status']===405,'HTTP history is read only');
    $b=curl_init();curl_setopt($b,CURLOPT_COOKIEFILE,'');$bt=http($b,'GET','/api/auth/csrf')['body']['data']['csrf_token'];http($b,'POST','/api/auth/login',['email'=>'b@history.invalid','password'=>$password],$bt);
    ok(http($b,'GET','/api/recommendation-history/'.$hid)['status']===404,'HTTP cross-account detail hidden');
    ok(http($b,'GET','/api/recommendation-history')['body']['data']['total']===0,'HTTP cross-account list isolated');
    ok(http($c,'GET','/api/recommendation-history?date_from=2026-02-30')['status']===422,'HTTP invalid filter rejected');
    $ctx=http($c,'GET','/api/rule-test?assessment_context=1&workout_id=1&expected_revision=2')['body']['data'];$httpBody['assessment_token']=$ctx['assessment_token'];
    $db->exec("CREATE TRIGGER fixture_save_failure BEFORE INSERT ON recommendation_assessments FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture failure'");
    $failed=http($c,'POST','/api/rule-test',$httpBody,$csrf);
    ok($failed['status']===503&&$failed['body']['error']['code']==='recommendation_save_failed'&&$failed['body']['data']['persistence']['state']==='unsaved','HTTP saving failure explicitly unsaved with computed result');
    $db->exec('DROP TRIGGER fixture_save_failure');
    $recover=http($c,'POST','/api/rule-test',$httpBody,$csrf);
    ok($recover['status']===200&&$recover['body']['data']['persistence']['saved'],'HTTP same-body recovery after saving failure');
    $ctx=http($c,'GET','/api/rule-test?assessment_context=1&workout_id=1&expected_revision=2')['body']['data'];$httpBody['assessment_token']=$ctx['assessment_token'];
    $beforeCount=$db->query('SELECT COUNT(*) FROM recommendation_assessments')->fetchColumn();
    $db->exec("UPDATE workouts SET revision=3,review_status='pending',confirmed_at=NULL WHERE id=1");
    ok(http($c,'POST','/api/rule-test',$httpBody,$csrf)['body']['error']['code']==='stale_record','HTTP stale reference cannot be saved');
    $httpBody['expected_revision']=3;
    ok(http($c,'POST','/api/rule-test',$httpBody,$csrf)['body']['error']['code']==='reference_context_limitation','HTTP unconfirmed reference cannot be saved');
    ok($beforeCount===$db->query('SELECT COUNT(*) FROM recommendation_assessments')->fetchColumn(),'HTTP invalid attempts create no successful history');
}finally{if(is_resource($proc)){proc_terminate($proc);proc_close($proc);}}
foreach($realBefore as $table=>$rows)ok($rows===$admin->query("SELECT * FROM fyp2_adaptive_dev.$table ORDER BY ".($table==='polar_connections'?'user_id':'id'))->fetchAll(PDO::FETCH_ASSOC),'actual '.$table.' contents unchanged');
ok($realTables===$admin->query('SHOW TABLES FROM fyp2_adaptive_dev')->fetchAll(PDO::FETCH_COLUMN),'actual table inventory unchanged by isolated tests');
ok(!array_diff($existing,$admin->query('SHOW DATABASES')->fetchAll(PDO::FETCH_COLUMN)),'existing schemas preserved');
echo "$checks checks passed on isolated schema $name. Test schema retained for review; temporary HTTP server stopped.\n";
