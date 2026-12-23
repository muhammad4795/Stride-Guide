<?php
declare(strict_types=1);
// Tests applied schema through restricted app credentials. All fixture rows rolled back.
if(PHP_SAPI!=='cli')exit(1);
$config=require dirname(__DIR__).'/src/bootstrap.php';
$db=Database::connect($config);
if($config['DB_NAME']!=='fyp2_adaptive_dev'||$config['DB_PORT']!=='3308')exit("Wrong target\n");
$passed=0;
function verify(bool $ok,string $label):void{global $passed;if(!$ok)throw new RuntimeException($label);$passed++;echo "PASS $label\n";}
function rejected(PDO $db,string $sql,array $args,int $code,string $label):void{
    try{$db->prepare($sql)->execute($args);}catch(PDOException $e){verify(($e->errorInfo[1]??0)===$code,$label);return;}throw new RuntimeException($label);
}
$before=[];
foreach(['users','workouts','condition_assessments','polar_connections','polar_imports'] as $t)$before[$t]=$db->query("SELECT * FROM $t ORDER BY ".($t==='polar_connections'?'user_id':'id'))->fetchAll();
$db->beginTransaction();
try {
    $users=[];$workouts=[];
    for($i=0;$i<2;$i++) {
        $q=$db->prepare('INSERT INTO users(email,password_hash,display_name) VALUES(?,?,?)');$q->execute(['migration-test-'.bin2hex(random_bytes(12)).'@example.invalid',password_hash(bin2hex(random_bytes(24)),PASSWORD_DEFAULT),'Rollback test']);$users[]=$db->lastInsertId();
        $q=$db->prepare("INSERT INTO workouts(user_id,source) VALUES(?,'polar')");$q->execute([$users[$i]]);$workouts[]=$db->lastInsertId();
    }
    $connection="INSERT INTO polar_connections(user_id,polar_user_id,token_ciphertext,connection_status,connected_at) VALUES(?,?,NULL,'disconnected',NOW())";
    $polar='test-'.bin2hex(random_bytes(8));
    $db->prepare($connection)->execute([$users[0],$polar]);
    rejected($db,$connection,[$users[1],$polar],1062,'Polar account uniqueness');
    rejected($db,'UPDATE polar_connections SET revision=0 WHERE user_id=?',[$users[0]],4025,'Connection revision constraint');
    rejected($db,"UPDATE polar_connections SET connection_status='connected' WHERE user_id=?",[$users[0]],4025,'Connected requires token');
    rejected($db,"UPDATE polar_connections SET connection_status='invalid' WHERE user_id=?",[$users[0]],4025,'Connection status constraint');
    $insert='INSERT INTO polar_imports(user_id,polar_user_id,exercise_id,workout_id,imported_at,mapping_version) VALUES(?,?,?,?,NOW(),?)';
    $db->prepare($insert)->execute([$users[0],$polar,'fixture-exercise',$workouts[0],'test']);
    rejected($db,$insert,[$users[0],$polar,'different',$workouts[1],'test'],1452,'Cross-owner workout rejected');
    rejected($db,$insert,[$users[1],$polar,'different',$workouts[1],'test'],1452,'Cross-owner connection rejected');
    rejected($db,$insert,[$users[0],$polar,'fixture-exercise',$workouts[0],'test'],1062,'Repeated import rejected');
    rejected($db,"UPDATE workouts SET review_status='confirmed' WHERE id=?",[$workouts[0]],4025,'Confirmation needs timestamp');
    rejected($db,"UPDATE workouts SET review_status='invalid' WHERE id=?",[$workouts[0]],4025,'Workout status constraint');
    rejected($db,'UPDATE workouts SET revision=0 WHERE id=?',[$workouts[0]],4025,'Workout revision constraint');
    $r=$db->query('SELECT * FROM workouts WHERE id='.(int)$workouts[0])->fetch();
    verify($r['review_status']==='pending'&&$r['confirmed_at']===null&&(int)$r['revision']===1,'Imported defaults remain pending');
    verify($r['started_at']===null&&$r['duration_seconds']===null&&$r['average_heart_rate_bpm']===null&&$r['exercise_intensity']===null,'Missing workout measurements accepted');
    $r=$db->query('SELECT * FROM polar_imports WHERE workout_id='.(int)$workouts[0])->fetch();
    verify($r['original_started_at']===null&&$r['original_duration_seconds']===null&&$r['original_average_heart_rate_bpm']===null,'Missing provenance measurements accepted');
    $db->prepare("UPDATE polar_connections SET connection_status='connected',token_ciphertext='fixture-not-real' WHERE user_id=?")->execute([$users[0]]);
    $db->prepare("UPDATE polar_connections SET connection_status='disconnected',token_ciphertext=NULL,revision=revision+1 WHERE user_id=?")->execute([$users[0]]);
    verify(true,'Restricted account inserts and updates permitted');
    $db->rollBack();
    foreach($before as $t=>$rows)verify($rows===$db->query("SELECT * FROM $t ORDER BY ".($t==='polar_connections'?'user_id':'id'))->fetchAll(),"$t contents preserved after rollback");
    echo "$passed MariaDB checks passed. Synthetic rows rolled back; auto-increment gaps may remain. No Polar calls.\n";
}catch(Throwable $e){if($db->inTransaction())$db->rollBack();fwrite(STDERR,'MariaDB checks failed: '.get_class($e).". Fixture rows rolled back.\n");exit(1);}
