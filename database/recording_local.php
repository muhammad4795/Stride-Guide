<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
$db = new PDO('mysql:host=127.0.0.1;port=3308;dbname=fyp2_adaptive_dev;charset=utf8mb4', 'root', getenv('FYP_SETUP_ROOT_PASSWORD') ?: '', [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
if (!str_contains($db->query('SELECT VERSION()')->fetchColumn(),'MariaDB')) throw new RuntimeException('Unexpected server.');
if ($db->query("SHOW COLUMNS FROM workouts LIKE 'intensity_rated_at'")->fetch()) throw new RuntimeException('Already/partly migrated: inspect before rerun.');
if ((int)$db->query("SELECT COUNT(*) FROM condition_assessments WHERE stress_level IS NOT NULL AND (stress_level<1 OR stress_level>10 OR stress_level<>FLOOR(stress_level))")->fetchColumn()) throw new RuntimeException('Legacy stress values need review; no changes made.');
if ((int)$db->query("SELECT COUNT(*) FROM workouts WHERE exercise_intensity IS NOT NULL AND BINARY exercise_intensity NOT IN ('Low','Medium','High')")->fetchColumn()) throw new RuntimeException('Legacy intensity values need review; no changes made.');
$counts=[];
foreach (['users','workouts','condition_assessments'] as $t) $counts[$t]=(int)$db->query("SELECT COUNT(*) FROM $t")->fetchColumn();
$db->exec("SET SESSION sql_mode='STRICT_TRANS_TABLES,NO_ZERO_DATE,NO_ZERO_IN_DATE,NO_ENGINE_SUBSTITUTION'");
$sql=preg_replace('/^--.*$/m','',file_get_contents(__DIR__.'/migrations/003_recording_workflow.sql'));
foreach(explode(';',$sql) as $statement) if(trim($statement)!=='') $db->exec($statement);
foreach($counts as $t=>$count) if((int)$db->query("SELECT COUNT(*) FROM $t")->fetchColumn()!==$count) throw new RuntimeException('Unexpected row count change.');
echo "Applied 003. All existing row counts preserved.\n";
