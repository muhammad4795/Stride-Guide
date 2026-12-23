<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
try {
    $cfg = require __DIR__.'/../web/src/bootstrap.php';
    if (($argv[1] ?? '') === 'db') {
        $db = Database::connect($cfg);
        $db->query('SELECT id FROM workouts LIMIT 0');
        $db->query('SELECT id FROM recommendation_assessments LIMIT 0');
        exit(0);
    }
    if (($argv[1] ?? '') === 'rf') {
        require_once __DIR__.'/../web/src/Services/Direction.php';
        $engine = Direction::configured($cfg);
        foreach ([[8,2,'Low'],[7,5,'Medium'],[6.99,5,'Medium']] as [$sleep,$stress,$effort]) {
            $policy = HeuristicRulesV04::evaluate($sleep,$stress,1800,$effort);
            $policy['temporary_condition'] = ['sleep_hours'=>$sleep,'stress_level'=>$stress];
            $out = $engine->apply($policy);
            if ($out['decision']['source'] !== 'rf_flags' || $out['decision']['check'] !== 'matched') exit(1);
        }
        exit(0);
    }
} catch (Throwable $e) { exit(1); }
exit(1);
