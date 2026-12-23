<?php
declare(strict_types=1);
// CLI-only, isolated browser-test fixture. Never targets an existing user account.
$config = require dirname(__DIR__).'/src/bootstrap.php';
if (PHP_SAPI !== 'cli' || $config['DB_NAME'] !== 'fyp2_adaptive_dev') exit(1);
$db = Database::connect($config);
$email = 'frontend-records-9c0e48b7@example.test';
$mode = $argv[1] ?? '';
$q = $db->prepare('SELECT id FROM users WHERE email=?'); $q->execute([$email]); $id = $q->fetchColumn();
if ($mode === 'create') {
    if ($id) throw new RuntimeException('Fixture already exists; inspect before reusing.');
    (new Users($db))->create(['email'=>$email,'password'=>'Frontend-Records-Test-42!','display_name'=>'Browser Test Runner','timezone'=>'Asia/Kuala_Lumpur']);
    echo "Synthetic browser fixture created.\n";
} elseif ($mode === 'expire-context' && $id) {
    $changed=0;
    session_save_path(dirname(__DIR__).'/storage/sessions');
    foreach (glob(session_save_path().'/sess_*') as $file) {
        $raw=file_get_contents($file);
        if (!str_contains($raw,'user_id|s:'.strlen((string)$id).':"'.$id.'";')) continue;
        session_id(substr(basename($file),5)); session_start();
        if (($_SESSION['user_id']??null)===(string)$id) {
            foreach ($_SESSION['stress_contexts']??[] as $token=>$context) {
                $_SESSION['stress_contexts'][$token]['cutoff']=(new DateTimeImmutable('yesterday'))->format('Y-m-d').' 23:59:59'; $changed++;
            }
        }
        session_write_close();
    }
    echo "Expired $changed test-only observation contexts to simulate crossing Malaysia midnight.\n";
} elseif ($mode === 'stale-workout' && $id) {
    $q=$db->prepare('UPDATE workouts SET duration_seconds=2100, revision=revision+1 WHERE user_id=? ORDER BY id DESC LIMIT 1'); $q->execute([$id]);
    echo "Advanced test workout revision: ".$q->rowCount()."\n";
} elseif ($mode === 'inspect' && $id) {
    foreach (['workouts','condition_assessments'] as $table) {
        $q=$db->prepare("SELECT * FROM $table WHERE user_id=? ORDER BY id");$q->execute([$id]);
        foreach ($q->fetchAll() as $row) { unset($row['create_request_hash'],$row['create_request_id'],$row['user_id']); echo json_encode($row)."\n"; }
    }
} elseif ($mode === 'cleanup' && $id) {
    $db->beginTransaction();
    foreach (['workouts','condition_assessments'] as $table) { $q=$db->prepare("DELETE FROM $table WHERE user_id=?");$q->execute([$id]); }
    $q=$db->prepare('DELETE FROM users WHERE id=? AND email=?'); $q->execute([$id,$email]); $db->commit();
    echo "Removed only the synthetic browser account and its records.\n";
} else { throw new RuntimeException('Unknown action or missing fixture.'); }
