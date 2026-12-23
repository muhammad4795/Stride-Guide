<?php
declare(strict_types=1);
// Explicit, one-time application of the owner-approved migration; never run by setup.
if (PHP_SAPI !== 'cli' || ($argv[1] ?? '') !== '--apply') exit("Usage: php database/polar_local.php --apply\n");
date_default_timezone_set('Asia/Kuala_Lumpur');
require_once dirname(__DIR__).'/web/config/load.php';
require_once dirname(__DIR__).'/web/src/Database.php';
$stage='preflight';
try {
    $config=loadConfig(dirname(__DIR__).'/.env');
    if ($config['DB_NAME']!=='fyp2_adaptive_dev'||$config['DB_HOST']!=='127.0.0.1'||$config['DB_PORT']!=='3308') throw new RuntimeException('Wrong target');
    $admin=$config;$admin['DB_USER']='root';$admin['DB_PASSWORD']=getenv('FYP_SETUP_ROOT_PASSWORD')?:'';
    $db=Database::connect($admin);
    $version=$db->query('SELECT VERSION()')->fetchColumn();
    if (!str_starts_with($version,'10.4.32-MariaDB')) throw new RuntimeException('Engine changed; review required');
    $tables=$db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);sort($tables);
    if ($tables!==['condition_assessments','users','workouts']) throw new RuntimeException('Unexpected or partly migrated tables');
    $before=[];$ddl=[];
    foreach($tables as $t) {
        $ddl[$t]=$db->query("SHOW CREATE TABLE `$t`")->fetch(PDO::FETCH_NUM)[1];
        if(!str_contains($ddl[$t],'ENGINE=InnoDB'))throw new RuntimeException('Nontransactional table');
        $before[$t]=$db->query("SELECT * FROM `$t` ORDER BY id")->fetchAll();
    }
    foreach(['intensity_rated_at','create_request_hash','started_at'] as $column) if(!str_contains($ddl['workouts'],'`'.$column.'`'))throw new RuntimeException('Missing prior migration');
    if(!str_contains($ddl['workouts'],'UNIQUE KEY `uq_workouts_owner` (`id`,`user_id`)'))throw new RuntimeException('Missing owner key');
    $stage='backup';
    $dir=dirname(__DIR__).'/web/storage/backups';
    if(!is_dir($dir)&&!mkdir($dir,0700,true))throw new RuntimeException('Backup directory unavailable');
    $backup=$dir.'/before-polar-004-'.date('Ymd-His').'.sql';
    $environment=getenv();$environment['MYSQL_PWD']=$admin['DB_PASSWORD'];
    $process=proc_open(['C:/xamp/mysql/bin/mysqldump.exe','--host=127.0.0.1','--port=3308','--user=root','--single-transaction','--routines','--triggers','--result-file='.$backup,'fyp2_adaptive_dev'],[0=>['file','NUL','r'],1=>['file','NUL','w'],2=>['file','NUL','w']],$pipes,null,$environment,['bypass_shell'=>true]);
    if(!is_resource($process)||proc_close($process)!==0||!is_file($backup)||filesize($backup)<100)throw new RuntimeException('Backup failed');
    $stage='migration';
    $sql=preg_replace('/^--.*$/m','',file_get_contents(__DIR__.'/migrations/004_polar_imports_REVIEW.sql'));
    foreach(explode(';',$sql) as $statement)if(trim($statement)!=='')$db->exec($statement);
    $stage='preservation verification';
    foreach($tables as $t) {
        if($ddl[$t]!==$db->query("SHOW CREATE TABLE `$t`")->fetch(PDO::FETCH_NUM)[1]||$before[$t]!==$db->query("SELECT * FROM `$t` ORDER BY id")->fetchAll())throw new RuntimeException('Existing table changed');
        echo $t.': '.count($before[$t])." rows, contents and definition unchanged.\n";
    }
    $stage='application permissions';
    $app=Database::connect($config);
    foreach(['polar_connections','polar_imports'] as $t)$app->query("SELECT * FROM `$t` WHERE 1=0");
    echo "Applied 004 on $version, fyp2_adaptive_dev:3308.\n";
    echo 'Private backup: '.$backup."\n";
    echo "Restricted application account can read both tables. Run web/tests/polar_mariadb.php next.\n";
} catch(Throwable $e) {
    // No DB exception text, credentials or records printed.
    fwrite(STDERR,"Stopped at $stage (".get_class($e)."). Inspect state before retrying; DDL may partially commit.\n");exit(1);
}
