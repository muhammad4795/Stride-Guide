<?php
declare(strict_types=1);
// Owner-approved, one-time local migration. Never invoked by a web request.
if (PHP_SAPI !== 'cli' || ($argv[1] ?? '') !== '--apply') exit("Usage: php database/history_local.php --apply\n");
require_once dirname(__DIR__).'/web/src/bootstrap.php';
$stage='preflight';
try {
    $config=loadConfig(dirname(__DIR__).'/.env');
    if ($config['DB_NAME']!=='fyp2_adaptive_dev'||$config['DB_HOST']!=='127.0.0.1'||$config['DB_PORT']!=='3308') throw new RuntimeException('Wrong target');
    if (($config['RECOMMENDATION_HISTORY_ENABLED']??'false')!=='false') throw new RuntimeException('Saving must remain disabled');
    $admin=$config;$admin['DB_USER']='root';$admin['DB_PASSWORD']=getenv('FYP_SETUP_ROOT_PASSWORD')?:'';
    $db=Database::connect($admin);
    $version=$db->query('SELECT VERSION()')->fetchColumn();
    if (!str_starts_with($version,'10.4.32-MariaDB')) throw new RuntimeException('Engine changed');
    $tables=$db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);sort($tables);
    if ($tables!==['condition_assessments','polar_connections','polar_imports','users','workouts']) throw new RuntimeException('Unexpected or partial schema');
    $triggers=$db->query('SHOW TRIGGERS')->fetchAll();
    foreach($triggers as $trigger) if($trigger['Trigger']==='recommendation_assessments_no_update') throw new RuntimeException('Trigger already exists');
    $before=[];$ddl=[];
    foreach($tables as $t) {
        $ddl[$t]=$db->query("SHOW CREATE TABLE `$t`")->fetch(PDO::FETCH_NUM)[1];
        if(!str_contains($ddl[$t],'ENGINE=InnoDB')) throw new RuntimeException('Nontransactional table');
        $key=$t==='polar_connections'?'user_id':'id';
        $before[$t]=$db->query("SELECT * FROM `$t` ORDER BY $key")->fetchAll();
    }
    foreach(['intensity_rated_at','create_request_hash','started_at'] as $column) if(!str_contains($ddl['workouts'],'`'.$column.'`')) throw new RuntimeException('Prior migration absent');
    if(!str_contains($ddl['workouts'],'UNIQUE KEY `uq_workouts_owner` (`id`,`user_id`)')) throw new RuntimeException('Owner key absent');
    $stage='backup';
    $dir=dirname(__DIR__).'/web/storage/backups';
    if(!is_dir($dir)&&!mkdir($dir,0700,true)) throw new RuntimeException('Backup directory unavailable');
    $backup=$dir.'/before-history-005-'.date('Ymd-His').'.sql';
    if(file_exists($backup)) throw new RuntimeException('Backup already exists');
    $environment=getenv();$environment['MYSQL_PWD']=$admin['DB_PASSWORD'];
    $proc=proc_open(['C:/xamp/mysql/bin/mysqldump.exe','--host=127.0.0.1','--port=3308','--user=root','--single-transaction','--routines','--triggers','--result-file='.$backup,'fyp2_adaptive_dev'],[0=>['file','NUL','r'],1=>['file','NUL','w'],2=>['file','NUL','w']],$pipes,null,$environment,['bypass_shell'=>true]);
    if(!is_resource($proc)||proc_close($proc)!==0||!is_file($backup)) throw new RuntimeException('Backup failed');
    $dump=file_get_contents($backup);
    if(!str_contains($dump,'Dump completed on')) throw new RuntimeException('Incomplete backup');
    foreach($tables as $t) if(!str_contains($dump,'CREATE TABLE `'.$t.'`')) throw new RuntimeException('Backup missing table');
    unset($dump,$environment);
    $stage='migration';
    $sql=preg_replace('/^--.*$/m','',file_get_contents(__DIR__.'/migrations/005_recommendation_history_REVIEW.sql'));
    foreach(explode(';',$sql) as $statement) if(trim($statement)!=='') $db->exec($statement);
    $stage='preservation verification';
    foreach($tables as $t) {
        $key=$t==='polar_connections'?'user_id':'id';
        if($ddl[$t]!==$db->query("SHOW CREATE TABLE `$t`")->fetch(PDO::FETCH_NUM)[1]||$before[$t]!==$db->query("SELECT * FROM `$t` ORDER BY $key")->fetchAll()) throw new RuntimeException('Existing data changed');
        echo "$t: ".count($before[$t])." rows; full contents and definition unchanged.\n";
    }
    $stage='new schema verification';
    $created=$db->query('SHOW CREATE TABLE recommendation_assessments')->fetch(PDO::FETCH_NUM)[1];
    foreach(['uq_assessment_retry','ix_assessment_owner_time','ix_assessment_reference_owner','fk_assessment_user','fk_assessment_reference','ck_assessment_revision','ck_assessment_direction','ck_assessment_status','ck_assessment_dimensions','ck_assessment_snapshot'] as $name) if(!str_contains($created,$name)) throw new RuntimeException('Missing constraint/index');
    $allTriggers=$db->query('SHOW TRIGGERS')->fetchAll();
    $new=array_values(array_filter($allTriggers,fn($t)=>$t['Trigger']==='recommendation_assessments_no_update'));
    if(count($new)!==1||$new[0]['Timing']!=='BEFORE'||$new[0]['Event']!=='UPDATE'||!str_contains($new[0]['Statement'],'45000')) throw new RuntimeException('Trigger invalid');
    $old=array_values(array_filter($allTriggers,fn($t)=>$t['Trigger']!=='recommendation_assessments_no_update'));
    if($old!==$triggers) throw new RuntimeException('Existing triggers changed');
    $stage='application grants verification';
    $app=Database::connect($config);
    if((int)$app->query('SELECT COUNT(*) FROM recommendation_assessments')->fetchColumn()!==0) throw new RuntimeException('Unexpected history');
    // Exercises SELECT/INSERT grants without creating any row or synthetic assessment.
    $app->exec('INSERT INTO recommendation_assessments SELECT * FROM recommendation_assessments WHERE 1=0');
    echo "Applied 005 on $version, fyp2_adaptive_dev:3308.\n";
    echo "New table empty; indexes, ownership/check constraints, trigger and app SELECT/INSERT grants verified.\n";
    echo "Saving remains disabled; private configuration unchanged.\nPrivate backup: $backup\n";
} catch(Throwable $e) {
    fwrite(STDERR,"Stopped at $stage. Inspect partial state before any retry; no automatic rollback or destructive cleanup. Details suppressed to protect credentials/data.\n");exit(1);
}
