<?php
declare(strict_types=1);
// Offline fixtures only. No .env, MariaDB, real tokens, network, or migration execution.
require_once dirname(__DIR__).'/src/Http/Api.php';
require_once dirname(__DIR__).'/src/Controllers/PolarController.php';
date_default_timezone_set('Asia/Kuala_Lumpur');
$passed=0;
foreach ([6=>'dns',7=>'connection',28=>'timeout',60=>'tls',77=>'tls',56=>'network'] as $number=>$reason) {
    check(PolarController::callbackFailureReason(new ApiError(502,PolarClient::networkErrorCode($number),'private'))===$reason,'safe transport category '.$reason);
}
foreach (['polar_state_invalid'=>'session','polar_account_conflict'=>'account','polar_network_error'=>'network','polar_api_error'=>'provider','unrecognized'=>'unknown'] as $code=>$reason) {
    check(PolarController::callbackFailureReason(new ApiError(400,$code,'private-provider-detail'))===$reason,'safe callback category '.$reason);
}
check(PolarController::callbackFailureReason(new RuntimeException('private-provider-detail'))==='unknown','unexpected callback error hides details');
function check(bool $ok,string $name): void {global $passed;if(!$ok)throw new RuntimeException($name);$passed++;echo "PASS $name\n";}
function fails(callable $f,string $code,string $name): void {
    try{$f();}catch(ApiError $e){check($e->errorCode===$code,$name);return;}throw new RuntimeException($name.' unexpectedly accepted');
}
final class FakePolar implements PolarGateway {
    public array $rows=[]; public string $polar='101'; public string $token='fixture-token-not-real'; public ?string $error=null;
    public int $calls=0; public ?Closure $duringFetch=null;
    public function exchange(string $code): array{return ['token'=>$this->token,'polar_id'=>$this->polar];}
    public function register(string $token,string $polarId,string $member): void {}
    public function exercises(string $token): array {$this->calls++;if($this->duringFetch)($this->duringFetch)();if($this->error)throw new ApiError(502,$this->error,'Fixture failure');return $this->rows;}
}
function fixtureDb(): PDO {
    $d=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $d->exec('PRAGMA foreign_keys=ON');
    // Portable test schema mirrors relevant FK/unique behavior, not a MariaDB migration test.
    $d->exec("CREATE TABLE users(id INTEGER PRIMARY KEY); INSERT INTO users VALUES(1),(2),(3);
        CREATE TABLE workouts(id INTEGER PRIMARY KEY AUTOINCREMENT,user_id INTEGER NOT NULL,source TEXT NOT NULL,sport_type TEXT,started_at TEXT,duration_seconds NUMERIC,average_heart_rate_bpm NUMERIC,exercise_intensity TEXT,review_status TEXT NOT NULL,revision INTEGER NOT NULL,confirmed_at TEXT,UNIQUE(id,user_id),FOREIGN KEY(user_id) REFERENCES users(id));
        CREATE TABLE polar_connections(user_id INTEGER PRIMARY KEY,polar_user_id TEXT NOT NULL UNIQUE,token_ciphertext TEXT,connection_status TEXT NOT NULL,connected_at TEXT,last_import_at TEXT,next_import_at TEXT,revision INTEGER NOT NULL,UNIQUE(user_id,polar_user_id),FOREIGN KEY(user_id) REFERENCES users(id));
        CREATE TABLE polar_imports(id INTEGER PRIMARY KEY AUTOINCREMENT,user_id INTEGER,polar_user_id TEXT,exercise_id TEXT,workout_id INTEGER UNIQUE,imported_at TEXT,mapping_version TEXT,original_sport_type TEXT,original_started_at TEXT,original_duration_seconds NUMERIC,original_average_heart_rate_bpm NUMERIC,UNIQUE(polar_user_id,exercise_id),FOREIGN KEY(user_id,polar_user_id) REFERENCES polar_connections(user_id,polar_user_id),FOREIGN KEY(workout_id,user_id) REFERENCES workouts(id,user_id));");
    return $d;
}
function cooldown(PDO $d):void{$d->exec('UPDATE polar_connections SET next_import_at=NULL');}
$config=['APP_ORIGIN'=>'http://127.0.0.1:8085','POLAR_CLIENT_ID'=>'fixture-public-id','POLAR_CLIENT_SECRET'=>'fixture-secret'];
$key=base64_encode(random_bytes(32));$vault=new PolarVault($key);
$cipher=$vault->seal('fixture-token','1','101');
check(!str_contains($cipher,'fixture-token')&&$vault->open($cipher,'1','101')==='fixture-token','encrypted token round trip');
check($cipher!==$vault->seal('fixture-token','1','101'),'fresh encryption nonce');
fails(fn()=>$vault->open($cipher,'2','101'),'polar_key_invalid','ciphertext bound to app owner');
fails(fn()=>$vault->open($cipher,'1','202'),'polar_key_invalid','ciphertext bound to Polar identity');
fails(fn()=>(new PolarVault(base64_encode(random_bytes(32))))->open($cipher,'1','101'),'polar_key_invalid','wrong key rejected');
$raw=base64_decode(substr($cipher,3));$raw[28]=chr(ord($raw[28])^1);
fails(fn()=>$vault->open('v1:'.base64_encode($raw),'1','101'),'polar_key_invalid','tampering rejected');
$session=[];$url=PolarConsent::begin('1',$config,$session,100);parse_str(parse_url($url,PHP_URL_QUERY),$query);
check(!str_contains($url,'fixture-secret')&&!str_contains($url,'fixture-token'),'authorization URL has no secret/token');
check($query['redirect_uri']==='http://127.0.0.1:8085/api/polar/callback','exact callback URI');
check(PolarConsent::consume('1',['state'=>$query['state'],'code'=>'fixture-code'],$session,101)==='fixture-code','same-session consent state accepted');
fails(function()use(&$session,$query){PolarConsent::consume('1',['state'=>$query['state'],'code'=>'fixture-code'],$session,102);},'polar_state_invalid','callback replay blocked');
foreach(['wrong-owner','expired','wrong-state','denied'] as $case){
    $session=[];PolarConsent::begin('1',$config,$session,100);$state=$session['polar_pending']['state'];
    fails(function()use(&$session,$case,$state){PolarConsent::consume($case==='wrong-owner'?'2':'1',['state'=>$case==='wrong-state'?'bad':$state,...($case==='denied'?['error'=>'access_denied']:['code'=>'fixture'])],$session,$case==='expired'?701:101);},$case==='denied'?'polar_consent_declined':'polar_state_invalid','consent '.$case);
    check(!isset($session['polar_pending']),'failed consent state consumed '.$case);
}
fails(fn()=>PolarConfig::ready($config),'polar_unavailable','default disabled');
$enabled=$config+['POLAR_ENABLED'=>'true','POLAR_TOKEN_KEY'=>$key];putenv('STRIDE_PRIVATE_HTTP_LOGS');
fails(fn()=>PolarConfig::ready($enabled),'polar_private_launch_required','unsafe logger startup refused');

check(PolarMapper::duration('PT2M14.032S')===134.032,'ISO fractional duration');
check(PolarMapper::duration('P1DT1H')===90000.0,'day duration conversion');
check(PolarMapper::duration('P1M')===null&&PolarMapper::duration('PT')===null,'ambiguous or malformed duration stays missing');
check(PolarMapper::start('2026-11-10T07:00:00',480)==='2026-11-10 07:00:00.000000','Malaysia offset applied once');
check(PolarMapper::start('2026-11-10T07:00:00',120)==='2026-11-10 13:00:00.000000','foreign timezone converted');
check(PolarMapper::start('2026-11-10T23:30:00Z',null)==='2026-11-11 07:30:00.000000','UTC date rollover');
check(PolarMapper::start('2026-11-10T07:00:00',null)===null,'unknown offset not guessed');
check(PolarMapper::start('2026-02-30T07:00:00',480)===null,'invalid calendar date stays missing');
check(PolarMapper::start('2026-11-10T07:00:00Z',480)===null,'conflicting timezone stays missing');
check(PolarMapper::map(['id'=>'X','polar_user'=>'https://www.polaraccesslink.com/v3/users/202'],'101')===null,'mismatched exercise owner skipped');
check(PolarMapper::map(['duration'=>'PT1H'],'101')===null,'no exercise ID means cannot deduplicate');
$m=PolarMapper::map(['id'=>'X','sport'=>'OTHER','heart_rate'=>['average'=>'90'],'duration'=>'bad','start_time'=>'bad','route'=>[['private'=>true]],'stress'=>8,'intensity'=>'High'],'101');
check($m['sport_type']==='OTHER'&&$m['duration_seconds']===null&&$m['average_heart_rate_bpm']===null&&$m['started_at']===null,'non-running identity and malformed missing measurements preserved');
check(!isset($m['route'],$m['stress'],$m['intensity']),'unneeded sensitive fields excluded');

$db=fixtureDb();$store=new PolarStore($db);$fake=new FakePolar();$service=new PolarService($store,$fake,$vault);
$db->exec("INSERT INTO workouts(user_id,source,review_status,revision,duration_seconds) VALUES(1,'manual','confirmed',3,123)");
$service->connect('1','fixture');
check($store->connection('1')['token_ciphertext']!==$fake->token,'database receives ciphertext only');
check(!str_contains(json_encode($service->status('1')),'token')&&!str_contains(json_encode($service->status('1')),'101'),'status excludes credentials and provider account ID');
fails(fn()=>$service->connect('2','fixture'),'polar_account_conflict','same Polar account cannot bind to second user');
fails(fn()=>$service->import('2'),'polar_not_connected','unconnected user cannot import another account');
$fake->rows=[['id'=>'RUN1','polar_user'=>'https://www.polaraccesslink.com/v3/users/101','start_time'=>'2026-11-10T07:00:00','start_time_utc_offset'=>480,'duration'=>'PT2M14.032S','heart_rate'=>['average'=>90],'sport'=>'RUNNING'],['id'=>'RUN2','sport'=>'RUNNING','detailed_sport_info'=>'TREADMILL_RUNNING'],['id'=>'OTHER1','sport'=>'OTHER'],['id'=>'UNKNOWN1'],['bad'=>'no-id']];
$r=$service->import('1');
check($r===['imported'=>2,'duplicates'=>0,'skipped_invalid'=>1,'imported_with_missing_measurements'=>1,'skipped_not_running'=>2],'mixed batch imports only running and counts excluded sports');
foreach(['RUNNING','JOGGING','ROAD_RUNNING','TRAIL_RUNNING','TREADMILL_RUNNING','TRACK_AND_FIELD_RUNNING','ULTRARUNNING_RUNNING'] as $sport)check(PolarMapper::runningSport(['sport'=>'OTHER','detailed_sport_info'=>$sport])===$sport,'accept declared running profile '.$sport);
foreach(['WALKING','CYCLING','OTHER','WATER_RUNNING','TRIATHLON','TRIATHLON_RUNNING','UNKNOWN','running'] as $sport)check(PolarMapper::runningSport(['sport'=>'RUNNING','detailed_sport_info'=>$sport])===null,'exclude non-allowlisted detailed profile '.$sport);
check(PolarMapper::runningSport(['sport'=>'RUNNING'])==='RUNNING'&&PolarMapper::runningSport([])===null,'basic running fallback and missing sport exclusion');
$workouts=$db->query("SELECT * FROM workouts WHERE source='polar' ORDER BY id")->fetchAll();
check(count($workouts)===2&&$workouts[0]['review_status']==='pending'&&$workouts[0]['confirmed_at']===null&&$workouts[0]['revision']===1,'import remains pending unconfirmed');
check($workouts[0]['exercise_intensity']===null&&$workouts[1]['average_heart_rate_bpm']===null,'missing intensity and HR not inferred');
check((int)$db->query("SELECT COUNT(*) FROM workouts WHERE source='manual' AND revision=3 AND duration_seconds=123")->fetchColumn()===1,'manual workout untouched');
$pid=(string)$workouts[0]['id'];$prov=$store->provenance('1',$pid);
check($prov['mapping_version']===PolarMapper::VERSION&&$prov['original_duration_seconds']===134.032,'normalized import provenance retained');
check($store->provenance('2',$pid)===null,'provenance owner scoped');
fails(fn()=>$service->import('1'),'polar_import_wait','local repeat rate limit');
cooldown($db);$db->exec("UPDATE workouts SET review_status='confirmed',revision=2,exercise_intensity='Low',duration_seconds=150 WHERE id=".(int)$pid);
$r=$service->import('1');check($r['duplicates']===2&&$r['imported']===0,'repeated import creates no duplicates');
$edited=$db->query('SELECT * FROM workouts WHERE id='.(int)$pid)->fetch();
check($edited['review_status']==='confirmed'&&$edited['duration_seconds']==150&&$edited['exercise_intensity']==='Low','repeat never overwrites review or manual correction');
$service->disconnect('1');check($store->connection('1')['token_ciphertext']===null,'disconnect removes credential');
check((int)$db->query("SELECT COUNT(*) FROM workouts WHERE source='polar'")->fetchColumn()===2,'disconnect retains saved workouts');
$service->connect('1','new-fixture-code');$r=$service->import('1');check($r['duplicates']===2,'reconnect still deduplicates');
$fake->polar='202';fails(fn()=>$service->connect('1','fixture'),'polar_account_conflict','account switching not silent');$fake->polar='101';
foreach(['polar_network_error','polar_api_error','polar_consent_required','polar_rate_limited','polar_reauthorize'] as $error){
    cooldown($db);$fake->error=$error;$last=$store->connection('1')['last_import_at'];
    fails(fn()=>$service->import('1'),$error,'API failure '.$error);
    check((int)$db->query('SELECT COUNT(*) FROM workouts')->fetchColumn()===3&&$store->connection('1')['last_import_at']===$last,'API failure preserves rows and success time '.$error);
}
check($store->connection('1')['connection_status']==='reauthorize'&&$store->connection('1')['token_ciphertext']===null,'401 disables invalid token');
$fake->error=null;$service->connect('1','fixture');$fake->rows=[];
check($service->import('1')['imported']===0,'empty API result succeeds without dummy workout');
cooldown($db);$fake->duringFetch=fn()=>$store->disconnect('1');
fails(fn()=>$service->import('1'),'polar_connection_changed','disconnect while fetching prevents commit');$fake->duringFetch=null;
$service->connect('1','fixture');$fake->rows=[['id'=>'NEW1','sport'=>'RUNNING'],['id'=>'FAIL','sport'=>'RUNNING']];
$db->exec("CREATE TRIGGER fail_import BEFORE INSERT ON polar_imports WHEN NEW.exercise_id='FAIL' BEGIN SELECT RAISE(ABORT,'fixture storage failure'); END");
try{$service->import('1');throw new RuntimeException('Expected DB failure');}catch(PDOException){check((int)$db->query('SELECT COUNT(*) FROM workouts')->fetchColumn()===3,'batch database failure rolls back all new workouts');}
$db->exec('DROP TRIGGER fail_import');
// Composite FK rejects deliberately mismatched ownership even outside service code.
try{$db->exec("INSERT INTO polar_imports(user_id,polar_user_id,exercise_id,workout_id) VALUES(2,'101','BAD',1)");throw new RuntimeException('Expected FK failure');}catch(PDOException){check(true,'test-store ownership foreign key');}

$calls=[];$responses=[[200,['access_token'=>'fixture-token','x_user_id'=>101]],[409,null],[200,['polar-user-id'=>101]],[204,null]];
$transport=function($url,$method,$headers,$body)use(&$calls,&$responses){$calls[]=[$url,$method];return array_shift($responses);};
$client=new PolarClient($config,$transport);check($client->exchange('fixture')['polar_id']==='101','token identity parsed');$client->register('fixture','101','stride-user-1');
check(str_ends_with($calls[2][0],'/v3/users/101'),'registration conflict verified with exact identity');
check($client->exercises('fixture')===[],'204 response mapped to empty list');
$client=new PolarClient($config,fn()=>[200,['polar-user-id'=>202]]);
fails(fn()=>$client->register('fixture','101','member'),'polar_identity_mismatch','registration mismatch rejected');
foreach([401=>'polar_reauthorize',403=>'polar_consent_required',429=>'polar_rate_limited',500=>'polar_api_error',302=>'polar_api_error'] as $http=>$error){$client=new PolarClient($config,fn()=>[$http,null]);fails(fn()=>$client->exercises('fixture'),$error,'HTTP '.$http.' safely mapped');}
$client=new PolarClient($config,fn()=>[200,['error'=>'private upstream content']]);fails(fn()=>$client->exercises('fixture'),'polar_invalid_response','unexpected list shape rejected');
// Pre-filter imports stay intact even when the same provider activity is returned again.
$db->exec("INSERT INTO workouts(user_id,source,sport_type,review_status,revision) VALUES(1,'polar','OTHER','pending',1)");
$before=$db->query('SELECT * FROM workouts ORDER BY id')->fetchAll();
cooldown($db);$fake->rows=[['id'=>'LEGACY_OTHER','sport'=>'OTHER']];
$filtered=$service->import('1');
check($filtered['imported']===0&&$filtered['skipped_not_running']===1&&$before===$db->query('SELECT * FROM workouts ORDER BY id')->fetchAll(),'filter preserves all previously saved workouts including other sports');
echo "$passed offline Polar checks passed. No migration applied, network request or real data used.\n";
