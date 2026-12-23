<?php
declare(strict_types=1);
// Explicit live check for a specified existing workout. Never runs as part of offline tests.
if(PHP_SAPI!=='cli'||($argv[1]??'')!=='--workout'||!ctype_digit($argv[2]??''))exit("Usage: php web/tests/polar_live_repeat.php --workout ID\n");
ini_set('display_errors','0');ini_set('log_errors','0');
try {
    $config=require dirname(__DIR__).'/src/bootstrap.php';
    require_once dirname(__DIR__).'/src/Controllers/PolarController.php';
    if(!PolarConfig::enabled($config)||$config['DB_NAME']!=='fyp2_adaptive_dev')throw new RuntimeException();
    $db=Database::connect($config);
    $q=$db->prepare("SELECT * FROM workouts WHERE id=? AND source='polar'");$q->execute([$argv[2]]);$target=$q->fetch();
    if(!$target)throw new RuntimeException();
    $owner=(string)$target['user_id'];
    $snapshot=function(string $table)use($db,$owner):array{
        $q=$db->prepare("SELECT * FROM $table WHERE user_id=? ORDER BY id");$q->execute([$owner]);return $q->fetchAll();
    };
    $before=$snapshot('workouts');$provenance=$snapshot('polar_imports');
    $store=new PolarStore($db);$connection=$store->connection($owner);
    if(!$connection||$connection['connection_status']!=='connected')throw new RuntimeException();
    if($connection['next_import_at']!==null&&$connection['next_import_at']>date('Y-m-d H:i:s')){
        echo "Cooldown active; no request made. Retry after ".$connection['next_import_at']." Malaysia time.\n";exit(2);
    }
    $service=new PolarService($store,new PolarClient($config),new PolarVault($config['POLAR_TOKEN_KEY']));
    $result=$service->import($owner);
    $after=array_column($snapshot('workouts'),null,'id');
    foreach($before as $row)if(($after[$row['id']]??null)!==$row)throw new RuntimeException();
    $afterProvenance=array_column($snapshot('polar_imports'),null,'id');
    foreach($provenance as $row)if(($afterProvenance[$row['id']]??null)!==$row)throw new RuntimeException();
    $q=$db->prepare('SELECT COUNT(*) FROM polar_imports WHERE workout_id=? AND user_id=?');$q->execute([$argv[2],$owner]);
    if((int)$q->fetchColumn()!==1)throw new RuntimeException();
    echo json_encode(['result'=>$result,'existing_workouts_unchanged'=>count($before),'existing_provenance_unchanged'=>count($provenance),'target_import_links'=>1,'target_review_status'=>$target['review_status'],'target_revision'=>(int)$target['revision'],'target_intensity_present'=>$target['exercise_intensity']!==null],JSON_PRETTY_PRINT).PHP_EOL;
}catch(ApiError $e){echo 'Check stopped: '.$e->errorCode.". No secrets logged.\n";exit(1);}
catch(Throwable $e){echo "Check failed; inspect service/state without printing credentials or raw payloads.\n";exit(1);}
