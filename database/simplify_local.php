<?php
declare(strict_types=1);
// One-time migration for this empty development schema, never other databases.
if (PHP_SAPI !== 'cli') exit(1);
$db = new PDO('mysql:host=127.0.0.1;port=3308;dbname=fyp2_adaptive_dev;charset=utf8mb4', 'root', getenv('FYP_SETUP_ROOT_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
if (!str_contains($db->query('SELECT VERSION()')->fetchColumn(), 'MariaDB')) throw new RuntimeException('Unexpected engine.');
$tables = $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN); sort($tables);
if ($tables !== ['condition_assessments', 'users', 'workout_review_events', 'workouts']) throw new RuntimeException('Not the expected pre-migration schema; refusing rerun.');
foreach ($tables as $table) {
    if ((int)$db->query("SELECT COUNT(*) FROM `$table`")->fetchColumn() !== 0) throw new RuntimeException('Populated database: stop for preservation/conversion planning.');
}
// Keep application writers stopped while executing this one-time DDL operation.
$sql = preg_replace('/^--.*$/m', '', file_get_contents(__DIR__ . '/migrations/002_simplify_core_malaysia_time.sql'));
foreach (explode(';', $sql) as $statement) if (trim($statement) !== '') $db->exec($statement);
echo "Applied 002 to empty fyp2_adaptive_dev. Three tables remain; no user data deleted.\n";
