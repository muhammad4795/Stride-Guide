<?php
declare(strict_types=1);
date_default_timezone_set('Asia/Kuala_Lumpur');
require_once dirname(__DIR__) . '/config/load.php';
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/Http/Api.php';
require_once __DIR__ . '/Http/Session.php';
require_once __DIR__ . '/Validation/AuthInput.php';
require_once __DIR__ . '/Repositories/Users.php';
require_once __DIR__ . '/Services/RateLimiter.php';
require_once __DIR__ . '/Controllers/AuthController.php';
require_once __DIR__ . '/Validation/RecordInput.php';
require_once __DIR__ . '/Services/ObservationContext.php';
require_once __DIR__ . '/Services/Records.php';
require_once __DIR__ . '/Controllers/RecordController.php';
return loadConfig(dirname(__DIR__, 2) . '/.env');
