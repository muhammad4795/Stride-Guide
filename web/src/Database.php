<?php
declare(strict_types=1);

final class Database
{
    public static function connect(array $config): PDO
    {
        $db = new PDO(
            'mysql:host=' . $config['DB_HOST'] . ';port=' . $config['DB_PORT'] .
            ';dbname=' . $config['DB_NAME'] . ';charset=utf8mb4',
            $config['DB_USER'], $config['DB_PASSWORD'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
             PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_STRINGIFY_FETCHES => true]
        );
        $db->exec("SET time_zone = '+08:00'");
        $db->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ZERO_DATE,NO_ZERO_IN_DATE,NO_ENGINE_SUBSTITUTION'");
        $db->exec('SET SESSION foreign_key_checks = 1');
        $db->exec('SET SESSION check_constraint_checks = 1');
        return $db;
    }
}
