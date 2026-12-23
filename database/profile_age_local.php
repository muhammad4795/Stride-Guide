<?php
declare(strict_types=1);
// One-time, owner-approved application only; never run from the web.
if(PHP_SAPI!=='cli'||($argv[1]??'')!=='--apply')exit("Usage: php database/profile_age_local.php --apply\n");
$config=require dirname(__DIR__).'/web/src/bootstrap.php';$stage='preflight';
try{
    if($config['DB_HOST']!=='127.0.0.1'||$config['DB_PORT']!=='3308'||$config['DB_NAME']!=='fyp2_adaptive_dev')throw new RuntimeException('Wrong target');
    $admin=$config;$admin['DB_USER']='root';$admin['DB_PASSWORD']=getenv('FYP_SETUP_ROOT_PASSWORD')?:'';
    $db=Database::connect($admin);$version=$db->query('SELECT VERSION()')->fetchColumn();
    if(!str_starts_with($version,'10.4.32-MariaDB'))throw new RuntimeException('Unexpected engine');
    $tables=$db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);sort($tables);
    if($tables!==['condition_assessments','polar_connections','polar_imports','recommendation_assessments','users','workouts'])throw new RuntimeException('Unexpected schema');
    $before=[];$ddl=[];
    foreach($tables as $t){
        $ddl[$t]=$db->query("SHOW CREATE TABLE `$t`")->fetch(PDO::FETCH_NUM)[1];
        if(!str_contains($ddl[$t],'ENGINE=InnoDB'))throw new RuntimeException('Nontransactional table');
        $key=$t==='polar_connections'?'user_id':'id';$before[$t]=$db->query("SELECT * FROM `$t` ORDER BY $key")->fetchAll();
    }
    if(str_contains($ddl['users'],'`age`')||str_contains($ddl['users'],'age_confirmed_at')||str_contains($ddl['users'],'ck_users_profile_age'))throw new RuntimeException('Already or partly installed');
    $triggers=$db->query('SHOW TRIGGERS')->fetchAll();
    $columns=$db->query('SHOW FULL COLUMNS FROM users')->fetchAll();$indexes=$db->query('SHOW INDEX FROM users')->fetchAll();
    $stage='backup';$dir=dirname(__DIR__).'/web/storage/backups';
    if(!is_dir($dir)&&!mkdir($dir,0700,true))throw new RuntimeException('Backup directory unavailable');
    $backup=$dir.'/before-profile-age-006-'.date('Ymd-His').'.sql';
    if(file_exists($backup))throw new RuntimeException('Backup collision');
    $env=getenv();$env['MYSQL_PWD']=$admin['DB_PASSWORD'];
    $proc=proc_open(['C:/xamp/mysql/bin/mysqldump.exe','--host=127.0.0.1','--port=3308','--user=root','--single-transaction','--routines','--triggers','--result-file='.$backup,'fyp2_adaptive_dev'],[0=>['file','NUL','r'],1=>['file','NUL','w'],2=>['file','NUL','w']],$pipes,null,$env,['bypass_shell'=>true]);
    if(!is_resource($proc)||proc_close($proc)!==0||!is_file($backup))throw new RuntimeException('Backup failed');
    $dump=file_get_contents($backup);
    if(!str_contains($dump,'Dump completed on'))throw new RuntimeException('Incomplete backup');
    foreach($tables as $t)if(!str_contains($dump,'CREATE TABLE `'.$t.'`'))throw new RuntimeException('Missing backup table');
    unset($dump,$env);
    $stage='migration';
    $sql=preg_replace('/^--.*$/m','',file_get_contents(__DIR__.'/migrations/006_profile_age_REVIEW.sql'));$db->exec(trim($sql));
    $stage='preservation verification';
    foreach($tables as $t){
        $key=$t==='polar_connections'?'user_id':'id';$after=$db->query("SELECT * FROM `$t` ORDER BY $key")->fetchAll();
        if($t==='users'){
            foreach($after as &$u){if($u['age']!==null||$u['age_confirmed_at']!==null)throw new RuntimeException('Age unexpectedly populated');unset($u['age'],$u['age_confirmed_at']);}unset($u);
        }elseif($ddl[$t]!==$db->query("SHOW CREATE TABLE `$t`")->fetch(PDO::FETCH_NUM)[1])throw new RuntimeException('Unrelated definition changed');
        if($after!==$before[$t])throw new RuntimeException('Existing row changed');
        echo "$t: ".count($after)." rows; all original values unchanged.\n";
    }
    $newColumns=$db->query('SHOW FULL COLUMNS FROM users')->fetchAll();
    if(array_slice($newColumns,0,count($columns))!==$columns||count($newColumns)!==count($columns)+2)throw new RuntimeException('Unexpected columns');
    $age=$newColumns[count($columns)];$stamp=$newColumns[count($columns)+1];
    if($age['Field']!=='age'||$age['Type']!=='smallint(5) unsigned'||$age['Null']!=='YES'||$age['Default']!==null||$stamp['Field']!=='age_confirmed_at'||$stamp['Type']!=='datetime(6)'||$stamp['Null']!=='YES'||$stamp['Default']!==null)throw new RuntimeException('Invalid column types');
    $newDdl=$db->query('SHOW CREATE TABLE users')->fetch(PDO::FETCH_NUM)[1];
    foreach(['ck_users_profile_age','ck_users_profile_age_confirmation'] as $check)if(!str_contains($newDdl,$check))throw new RuntimeException('Missing CHECK');
    // Index cardinality is an estimate and may legitimately change after ALTER.
    $newIndexes=$db->query('SHOW INDEX FROM users')->fetchAll();
    foreach($indexes as &$i)unset($i['Cardinality']);unset($i);foreach($newIndexes as &$i)unset($i['Cardinality']);unset($i);
    if($indexes!==$newIndexes||$triggers!==$db->query('SHOW TRIGGERS')->fetchAll())throw new RuntimeException('Indexes/triggers changed');
    $stage='app grants';$app=Database::connect($config);
    $app->query('SELECT age,age_confirmed_at FROM users WHERE 1=0');
    $app->exec('UPDATE users SET age=NULL,age_confirmed_at=NULL WHERE 1=0');
    echo "Applied 006 on $version, fyp2_adaptive_dev:3308. All existing ages/timestamps NULL.\n";
    echo "Column types, CHECKs, prior indexes/triggers and app SELECT/UPDATE permissions verified. Configuration unchanged.\nPrivate backup: $backup\n";
}catch(Throwable $e){fwrite(STDERR,"Stopped at $stage. Inspect state before retry; no automatic rollback. Private error details suppressed.\n");exit(1);}
