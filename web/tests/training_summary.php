<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(1);
$root=dirname(__DIR__,2);
$config=require $root.'/web/src/bootstrap.php';
require_once $root.'/web/src/Services/TrainingSummary.php';
require_once $root.'/web/src/Services/RunningActivity.php';
require_once $root.'/web/src/Services/RecommendationHistory.php';
$checks=0;
function checkTraining(bool $ok,string $label):void{
    global $checks;
    if(!$ok)throw new RuntimeException($label);
    $checks++;echo "PASS $label\n";
}
$name='fyp2_training_test_'.date('Ymd_His').'_'.bin2hex(random_bytes(3));
$config=['DB_HOST'=>'127.0.0.1','DB_PORT'=>'3308','DB_NAME'=>$name,'DB_USER'=>'root',
    'DB_PASSWORD'=>getenv('FYP_SETUP_ROOT_PASSWORD')?:'','SESSION_SECURE'=>'false','POLAR_ENABLED'=>'false',
    'RF_ENABLED'=>'false','RECOMMENDATION_HISTORY_ENABLED'=>'true','APP_ORIGIN'=>'http://127.0.0.1:8097'];
$admin=new PDO('mysql:host=127.0.0.1;port=3308','root',$config['DB_PASSWORD']);
$admin->exec("CREATE DATABASE $name CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$db=Database::connect($config);
checkTraining($db->query('SELECT DATABASE()')->fetchColumn()===$name,'isolated schema');
foreach(['users','workouts','recommendation_assessments','polar_imports'] as $table)
    $db->exec("CREATE TABLE $table LIKE fyp2_adaptive_dev.$table");
$password=bin2hex(random_bytes(12));
$register=$db->prepare('INSERT INTO users(email,password_hash,display_name,created_at) VALUES(?,?,?,?)');
foreach(['runner','new'] as $user)$register->execute([$user.'@training.invalid',password_hash($password,PASSWORD_DEFAULT),$user,$user==='runner'?'2022-01-01':'2025-01-01']);
$clock=new DateTimeImmutable('2025-01-01T04:30:00Z');
$service=new TrainingSummary($db,'1','2022-01-01',$clock);
$new=new TrainingSummary($db,'2','2025-01-01',$clock);
$examples=[];
$empty=$examples['empty_month']['data']=$new->calendar(['month'=>'2024-02']);
checkTraining(count($empty['days'])===29&&$empty['total_runs']===0&&$empty['days'][28]['items']===[],'empty leap month');
$zero=$examples['new_user']['data']=$new->weekly([]);
checkTraining($zero['selected']['total_runs']===0&&$zero['latest_run']===null&&$zero['selected']['average_hr_bpm']===null&&$zero['comparison']['total_runs']['change_pct']===null,'new user and zero denominator');
checkTraining($zero['selected']['week_start']==='2024-12-30'&&$zero['selected']['week_end']==='2025-01-05'&&$zero['partial_week'],'Malaysia year crossing week');
$insert=$db->prepare('INSERT INTO workouts(user_id,source,sport_type,started_at,duration_seconds,exercise_intensity,average_heart_rate_bpm,review_status,confirmed_at,revision) VALUES(?,?,?,?,?,?,?,?,?,?)');
function addRun($date,$seconds=100,$rating='Low',$hr=130,$source='manual',$sport='running',$status='confirmed',$owner=1,$revision=1){
    global $db,$insert;
    $insert->execute([$owner,$source,$sport,$date,$seconds,$rating,$hr,$status,$status==='confirmed'?'2025-01-01':null,$revision]);
    return $db->lastInsertId();
}
$ref=addRun('2024-02-29 00:00:00',100.125);
$polar=addRun('2024-02-29 00:00:00',200.250,'High',160,'polar','ROAD_RUNNING');
$missing=addRun('2024-02-29 23:59:59.999999',null,null,null);
addRun('2024-03-01 00:00:00',null,'Medium',0);
addRun('2024-01-31 23:59:59.999999');
foreach(['pending','rejected'] as $s)addRun('2024-02-12',100,'Low',130,'manual','running',$s);
$reopened=addRun('2024-02-10');
$db->exec("UPDATE workouts SET revision=2,review_status='pending',confirmed_at=NULL WHERE id=$reopened");
foreach(['CYCLING',null,'Running','running '] as $sport)addRun('2024-02-10',200,'Low',120,'manual',$sport);
addRun(null);
addRun('2024-02-29',999,'High',150,'manual','running','confirmed',2);
$month=$examples['populated_month']['data']=$service->calendar(['month'=>'2024-02']);
$day=$month['days'][28];
checkTraining($month['total_runs']===3&&$day['total_runs']===3&&$day['total_duration_seconds']===300.375&&$day['duration_status']==='partial','same-time distinct IDs, date edges, exclusions and known total');
checkTraining(array_column($day['items'],'id')===[$ref,$polar,$missing]&&$day['items'][1]['source']==='polar'&&$day['items'][2]['average_heart_rate_bpm']===null&&$day['items'][2]['exercise_intensity']===null,'stable source, ID, missing fields');
checkTraining($new->calendar(['month'=>'2024-02'])['total_runs']===1,'separate owner calendar');
checkTraining($service->calendar([])['previous_month']==='2024-12'&&$service->calendar(['month'=>'2024-12'])['next_month']==='2025-01','monthly navigation');
$unrated=$examples['incomplete_measurements']['data']=$service->weekly(['date'=>'2024-02-29']);
$a=$unrated['selected'];
checkTraining($a['runs_with_hr']===2&&$a['average_hr_bpm']==145&&$a['rated_runs']===3&&$a['intensity']['Low']['pct']===100/3,'nonpositive HR excluded, rated denominator');
checkTraining($a['days'][4]['total_duration_seconds']===null&&$a['days'][4]['duration_status']==='unavailable'&&$a['average_duration_seconds']===150.1875,'missing durations excluded');
checkTraining($unrated['comparison']['total_duration_seconds']['change_pct']===null&&$unrated['comparison']['total_runs']['change_pct']===null,'no misleading zero-base percentages');
addRun('2024-12-16',480,'Low',100);
addRun('2024-12-22 23:59:59.999999',120,'Medium',150);
addRun('2024-12-23',300,'Low',120);
addRun('2024-12-25 12:30:00',600,'High',140);
addRun('2024-12-25 12:30:00.000001',100,'Medium',130);
addRun('2024-12-29 23:59:59.999999',200,'Low',150);
addRun('2024-12-30',500,'Low',125);
addRun('2024-12-31 23:59:59.999999',400,'Medium',135);
addRun('2025-01-01 12:30:00',900,'Low',160);
addRun('2025-01-01 12:30:00.000001',9000);
$history=new RecommendationHistory($db,'1');
$record=(new Records($db,'1',true))->find($ref);
foreach([['2024-12-30',8,2],['2024-12-31',8,5],['2025-01-01 12:30:00',6,9],['2025-01-01 12:31',6,9],['2024-12-25 12:31',8,2]] as [$time,$sleep,$stress]){
    $at=new DateTimeImmutable($time);$session=[];
    $ctx=RuleTestAssessment::issue($record,'1',1,$session,$at);
    $body=['workout_id'=>$ref,'expected_revision'=>1,'expected_owner'=>'1','assessment_token'=>$ctx['assessment_token'],'sleep_hours'=>$sleep,'stress_level'=>$stress,'condition_mode'=>'current','context_confirmed'=>true];
    $history->assess($body,$session,$at);$history->assess($body,$session,$at);
}
$week=$examples['partial_week']['data']=$service->weekly([]);
$a=$week['selected'];$b=$week['previous'];$changes=$week['comparison'];
checkTraining($a['total_runs']===3&&$b['total_runs']===2&&$b['total_duration_seconds']==900&&$a['total_duration_seconds']==1800,'equivalent elapsed Malaysia periods to microsecond');
checkTraining($a['days'][2]['coverage']==='partial'&&$b['days'][3]['total_runs']===null&&$a['days'][6]['coverage']==='outside','future and previous tail excluded');
checkTraining($a['active_days']===3&&$a['longest_duration_seconds']==900&&$a['average_duration_seconds']==600&&$a['average_hr_bpm']==140,'weekly measurement arithmetic');
checkTraining($changes['total_runs']==['difference'=>1,'change_pct'=>50]&&$changes['total_duration_seconds']['change_pct']==100&&$changes['average_duration_seconds']['difference']==150&&$changes['average_hr_bpm']['difference']==10,'week comparisons');
checkTraining(abs($changes['intensity']['Low']['percentage_points']-16.6666667)<1e-6&&$changes['intensity']['Medium']['change_pct']===null,'distribution change and zero prior group');
checkTraining($a['recommendations']['directions']===['Increase'=>1,'Maintain'=>1,'Reduce'=>1]&&$b['recommendations']['total']===0,'assessment dates, cutoff and retry deduplication');
checkTraining($week['latest_run']['duration_seconds']==900&&$week['latest_run']['started_at']==='2025-01-01T12:30:00.000000+08:00','latest as of Malaysia time');
checkTraining($week['insights'][1]['count']===1&&$week['insights'][2]['pct']==100,'structured insights');
$full=$examples['complete_week']['data']=$service->weekly(['date'=>'2024-12-29']);
$activity=(new RunningActivity($db,'1'))->summary(['date_from'=>'2024-12-23','date_to'=>'2024-12-29']);
checkTraining(!$full['partial_week']&&$full['selected']['total_runs']===4&&$full['selected']['total_duration_seconds']==1200&&$full['selected']['recommendations']['total']===1,'complete week includes Sunday');
foreach(['total_runs','total_duration_seconds','duration_status','runs_with_duration'] as $k)
    checkTraining($full['selected'][$k]===$activity['summary'][$k],"activity parity $k");
$recent=(new TrainingSummary($db,'1','2024-12-29',$clock))->weekly([]);
checkTraining($recent['comparison']['total_runs']['change_pct']===null&&$recent['comparison']['average_hr_bpm']['difference']===null,'account coverage restriction');
foreach([['month'=>'2024-2'],['month'=>'2024-13'],['date'=>'2025-02-29'],['date'=>'2025-01-06'],['date'=>[]],['user_id'=>'2']] as $invalid){
    try{isset($invalid['month'])?$service->calendar($invalid):$service->weekly($invalid);throw new Exception('Expected validation');}
    catch(ApiError $e){checkTraining($e->status===422,'invalid dates or owner override');}
}
addRun('2024-02-22',123,'Low',150);
$gaps=$service->weekly(['date'=>'2024-02-29'])['comparison'];
checkTraining($gaps['total_runs']['change_pct']==300&&$gaps['average_hr_bpm']['difference']===null&&
    $gaps['intensity']['Low']['percentage_points']===null&&$gaps['total_duration_seconds']['change_pct']===null,'gaps suppress only affected comparisons');
addRun('2024-06-03',0,null,null);
addRun('2024-06-10',60,null,null);
$none=$service->weekly(['date'=>'2024-06-10']);
checkTraining($none['selected']['intensity']['High']['pct']===null&&$none['selected']['average_hr_bpm']===null&&
    $none['comparison']['total_duration_seconds']['difference']==60&&$none['comparison']['total_duration_seconds']['change_pct']===null,'zero duration baseline and no rated observations');
checkTraining($service->calendar([])['days'][1]['coverage']==='outside'&&$service->calendar([])['days'][1]['total_runs']===null,'future calendar days unavailable');
$before=$history->listing([])['total'];
// Private temporary HTTP copy uses a free loopback port and isolated configuration.
$socket=stream_socket_server('tcp://127.0.0.1:0');
$host=stream_socket_get_name($socket,false);fclose($socket);
$config['APP_ORIGIN']='http://'.$host;
$dir=$root.'/web/storage/'.$name;
foreach(['src','config','public'] as $folder){
    $base=$root.'/web/'.$folder;
    mkdir($dir.'/web/'.$folder,0700,true);
    $paths=$folder==='public'?[$base.'/index.php',$base.'/router.php']:new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base,FilesystemIterator::SKIP_DOTS));
    foreach($paths as $file){
        $to=$dir.'/web/'.$folder.'/'.substr((string)$file,strlen($base)+1);
        if(!is_dir(dirname($to)))mkdir(dirname($to),0700,true);
        copy((string)$file,$to);
    }
}
$lines=[];foreach($config as $k=>$v)$lines[]=$k.'='.$v;
file_put_contents($dir.'/.env',implode("\n",$lines));
$proc=proc_open([PHP_BINARY,'-d','display_errors=0','-d','log_errors=0','-S',$host,'-t',$dir.'/web/public',$dir.'/web/public/router.php'],[0=>['file','NUL','r'],1=>['file','NUL','w'],2=>['file','NUL','w']],$pipes,$dir);
function requestTraining($c,$path,$body=null,$csrf=''){
    global $host;
    curl_setopt_array($c,[CURLOPT_URL=>'http://'.$host.$path,CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>4,
        CURLOPT_HTTPHEADER=>['Content-Type: application/json','X-CSRF-Token: '.$csrf],
        CURLOPT_POSTFIELDS=>$body===null?null:json_encode($body),CURLOPT_CUSTOMREQUEST=>$body===null?'GET':'POST']);
    $raw=curl_exec($c);return [curl_getinfo($c,CURLINFO_HTTP_CODE),json_decode($raw?:'{}',true)];
}
try{
    foreach(['runner','new'] as $who){
        $c=curl_init();curl_setopt($c,CURLOPT_COOKIEFILE,'');
        for($i=0;$i<40;$i++){[$status,$response]=requestTraining($c,'/api/auth/csrf');if($status===200)break;usleep(50000);}
        checkTraining(requestTraining($c,'/api/training-calendar')[0]===401&&requestTraining($c,'/api/weekly-summary')[0]===401,'anonymous access denied');
        checkTraining(requestTraining($c,'/api/auth/login',['email'=>$who.'@training.invalid','password'=>$password],$response['data']['csrf_token'])[0]===200,'fixture login');
        $count=$who==='runner'?4:1;
        checkTraining(requestTraining($c,'/api/training-calendar?month=2024-02')[1]['data']['total_runs']===$count,'HTTP own calendar');
        checkTraining(requestTraining($c,'/api/weekly-summary?date=2024-12-29')[1]['data']['selected']['recommendations']['total']===($who==='runner'?1:0),'HTTP own recommendations');
        checkTraining(requestTraining($c,'/api/weekly-summary?owner=1')[0]===422&&requestTraining($c,'/api/training-calendar',[])[0]===405,'read-only contract');
        $shortcut="/api/rule-test?assessment_context=1&workout_id=$ref&expected_revision=";
        checkTraining(requestTraining($c,"/api/workouts/$ref")[0]===($who==='runner'?200:404),'history shortcut owner');
        checkTraining(requestTraining($c,$shortcut.'1')[0]===($who==='runner'?200:404),'recommendation shortcut owner');
        if($who==='runner'){
            checkTraining(requestTraining($c,$shortcut.'2')[0]===409,'stale reference rejected');
            foreach([$reopened,$missing] as $id){
                $revision=$id===$reopened?2:1;
                checkTraining(requestTraining($c,"/api/rule-test?assessment_context=1&workout_id=$id&expected_revision=$revision")[0]===422,'invalid reference stays blocked');
            }
        }
    }
    checkTraining($history->listing([])['total']===$before,'no shortcut or calendar assessment writes');
    $db->exec("UPDATE users SET account_status='disabled' WHERE id=2");
    checkTraining(requestTraining($c,'/api/weekly-summary')[0]===401&&requestTraining($c,'/api/training-calendar')[0]===401,'disabled owner denied');
    $db->exec("UPDATE users SET account_status='active' WHERE id=2");
    // Simulate an absent assessment table via a separate fixture schema with only users and workouts.
    $outage=$name.'_limited';
    $admin->exec("CREATE DATABASE $outage");
    foreach(['users','workouts'] as $t)$admin->exec("CREATE TABLE $outage.$t AS SELECT * FROM $name.$t");
    file_put_contents($dir.'/.env',str_replace('DB_NAME='.$name,'DB_NAME='.$outage,implode("\n",$lines)));
    checkTraining(requestTraining($c,'/api/weekly-summary')[0]===503&&requestTraining($c,'/api/training-calendar')[0]===200&&
        requestTraining($c,'/api/running-activity?date_from=2024-02-01&date_to=2024-02-29')[0]===200,'failed summary isolated from calendar and activity');
}finally{
    proc_terminate($proc);proc_close($proc);
    file_put_contents($dir.'/.env','');
}
file_put_contents($root.'/docs/TRAINING_API_EXAMPLES.json',json_encode($examples,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n");
echo "$checks checks passed on $name\n";
