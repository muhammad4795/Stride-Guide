<?php
declare(strict_types=1);
$config = require dirname(__DIR__) . '/src/bootstrap.php';
if (PHP_SAPI !== 'cli' || $config['DB_NAME'] !== 'fyp2_adaptive_dev') exit(1);
$db = Database::connect($config);
$passed = 0;
function check(bool $ok, string $label): void { global $passed; if (!$ok) throw new RuntimeException($label); $passed++; echo "PASS $label\n"; }
function rejected(PDO $db, string $sql, array $args, string $label, array $codes): void {
    try { $q = $db->prepare($sql); $q->execute($args); }
    catch (PDOException $e) { check(in_array((int)($e->errorInfo[1] ?? 0), $codes, true), $label . ' expected SQL error'); return; }
    throw new RuntimeException('Unexpected success: ' . $label);
}
$db->beginTransaction();
try {
    $token = bin2hex(random_bytes(8));
    $insert = $db->prepare('INSERT INTO users(email,password_hash,display_name) VALUES(?,?,?)');
    $insert->execute(["a-$token@example.test", 'fixture-only', 'Test A']); $a = $db->lastInsertId();
    $insert->execute(["b-$token@example.test", 'fixture-only', 'Test B']); $b = $db->lastInsertId();
    $q = $db->prepare('INSERT INTO workouts(user_id,source) VALUES(?,?)'); $q->execute([$a,'manual']); $w = $db->lastInsertId();
    $row = $db->query("SELECT * FROM workouts WHERE id=$w")->fetch();
    check($row['duration_seconds'] === null && $row['average_heart_rate_bpm'] === null && $row['exercise_intensity'] === null, 'nullable workout values');
    check($row['review_status'] === 'pending' && $row['revision'] === '1' && $row['confirmed_at'] === null, 'pending revision one defaults');
    $q = $db->prepare('INSERT INTO condition_assessments(user_id) VALUES(?)'); $q->execute([$a]);
    $row = $db->query('SELECT * FROM condition_assessments WHERE id=' . $db->lastInsertId())->fetch();
    check($row['sleep_hours'] === null && $row['stress_level'] === null, 'nullable independent conditions');
    rejected($db, 'INSERT INTO users(email,password_hash,display_name) VALUES(?,?,?)', ["a-$token@example.test",'x','x'], 'duplicate email', [1062]);
    rejected($db, 'INSERT INTO workouts(user_id,source) VALUES(?,?)', [0,'manual'], 'nonexistent owner', [1452]);
    rejected($db, 'UPDATE workouts SET revision=0 WHERE id=?', [$w], 'zero workout revision', [4025]);
    rejected($db, 'UPDATE condition_assessments SET revision=0 WHERE user_id=?', [$a], 'zero assessment revision', [4025]);
    rejected($db, 'UPDATE workouts SET review_status=? WHERE id=?', ['invalid',$w], 'invalid status', [4025]);
    rejected($db, 'UPDATE workouts SET review_status=? WHERE id=?', ['confirmed',$w], 'confirmation without timestamp', [4025]);
    rejected($db, 'UPDATE workouts SET confirmed_at=NOW(6) WHERE id=?', [$w], 'pending with timestamp', [4025]);
    $db->exec("UPDATE workouts SET started_at='2026-09-17 07:30:00',review_status='confirmed', confirmed_at=NOW(6), revision=2 WHERE id=$w");
    check($db->query("SELECT started_at FROM workouts WHERE id=$w")->fetchColumn() === '2026-09-17 07:30:00.000000', 'Malaysia workout start round trip');
    rejected($db, 'DELETE FROM users WHERE id=?', [$a], 'user deletion restriction', [1451]);
    $db->exec("UPDATE workouts SET review_status='pending',confirmed_at=NULL,revision=3 WHERE id=$w");
    check(true, 'valid reopening');
    $stale = $db->prepare('UPDATE workouts SET revision=revision+1 WHERE id=? AND user_id=? AND revision=?');
    $stale->execute([$w,$a,2]); check($stale->rowCount() === 0, 'stale revision predicate changes no rows');
    $columns = $db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()")->fetchAll(PDO::FETCH_COLUMN);
    check(!array_intersect(['fitness_level','measurement_context','started_at_utc','original_utc_offset_minutes'],$columns), 'removed columns absent');
    $stale->execute([$w,$b,3]); check($stale->rowCount() === 0, 'other owner predicate changes no rows');
    check($db->query("SELECT timezone FROM users WHERE id=$a")->fetchColumn() === 'Asia/Kuala_Lumpur', 'Malaysia account default');
    check($db->query('SELECT @@session.time_zone')->fetchColumn() === '+08:00', 'Malaysia database session');
    check(date_default_timezone_get() === 'Asia/Kuala_Lumpur', 'Malaysia PHP timezone');
    check((int)$db->query('SELECT TIMESTAMPDIFF(SECOND,UTC_TIMESTAMP(),NOW())')->fetchColumn() === 28800, 'Malaysia database clock');
    check(abs(strtotime($db->query("SELECT created_at FROM users WHERE id=$a")->fetchColumn()) - time()) < 5, 'stored timestamp uses Malaysia time');
    $tables = $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN); sort($tables);
    check($tables === ['condition_assessments','users','workouts'], 'exactly three core tables');
} finally { $db->rollBack(); }
echo "$passed database checks passed; fixtures rolled back.\n";
