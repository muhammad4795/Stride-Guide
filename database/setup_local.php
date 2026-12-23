<?php
declare(strict_types=1);
// CLI only, creates precisely one fresh schema and one restricted account.
if (PHP_SAPI !== 'cli') exit(1);
$root = dirname(__DIR__);
$name = 'fyp2_adaptive_dev';
$user = 'fyp2_dev_app';
if (is_file($root . '/.env')) throw new RuntimeException('Refusing to overwrite .env.');
$db = new PDO('mysql:host=127.0.0.1;port=3308;charset=utf8mb4', 'root', getenv('FYP_SETUP_ROOT_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$version = $db->query('SELECT VERSION()')->fetchColumn();
if (!str_contains($version, 'MariaDB')) throw new RuntimeException('Expected XAMPP MariaDB on 3308.');
$before = $db->query('SHOW DATABASES')->fetchAll(PDO::FETCH_COLUMN);
if (in_array($name, $before, true)) throw new RuntimeException('Target database already exists; nothing changed.');
$q = $db->prepare('SELECT COUNT(*) FROM mysql.user WHERE User = ?'); $q->execute([$user]);
if ((int)$q->fetchColumn() !== 0) throw new RuntimeException('Target account already exists; nothing changed.');
$db->exec("SET SESSION sql_mode='STRICT_TRANS_TABLES,NO_ZERO_DATE,NO_ZERO_IN_DATE,NO_ENGINE_SUBSTITUTION'");
$db->exec("SET time_zone='+00:00'");
$db->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$db->exec("USE `$name`");
foreach (['001_core_foundation.sql', '002_simplify_core_malaysia_time.sql', '003_recording_workflow.sql'] as $migration) {
    $sql = preg_replace('/^--.*$/m', '', file_get_contents(__DIR__ . '/migrations/' . $migration));
    foreach (explode(';', $sql) as $statement) if (trim($statement) !== '') $db->exec($statement);
}
$password = bin2hex(random_bytes(32));
$db->exec("CREATE USER '$user'@'127.0.0.1' IDENTIFIED BY " . $db->quote($password));
$db->exec("GRANT SELECT, INSERT, UPDATE, DELETE ON `$name`.* TO '$user'@'127.0.0.1'");
$env = "APP_ORIGIN=http://127.0.0.1:8085\nDB_HOST=127.0.0.1\nDB_PORT=3308\nDB_NAME=$name\nDB_USER=$user\nDB_PASSWORD=$password\nSESSION_SECURE=false\n";
$file = fopen($root . '/.env', 'x');
if (!$file) throw new RuntimeException('Could not create local configuration.');
fwrite($file, $env); fclose($file);
$after = $db->query('SHOW DATABASES')->fetchAll(PDO::FETCH_COLUMN);
if (array_diff($before, $after) || array_values(array_diff($after, $before)) !== [$name]) throw new RuntimeException('Unexpected database inventory difference.');
echo "Created $name on $version, port 3308; three tables; restricted application account.\n";
echo 'Existing schemas preserved: ' . count($before) . ". No existing table statements executed.\n";
echo "Local credentials saved to ignored .env; credential values not printed.\n";
