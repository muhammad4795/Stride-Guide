<?php
declare(strict_types=1);
ini_set('display_errors', '0');
try {
    $config = require dirname(__DIR__) . '/src/bootstrap.php';
    $expectedHost = parse_url($config['APP_ORIGIN'], PHP_URL_HOST);
    $port = parse_url($config['APP_ORIGIN'], PHP_URL_PORT);
    if ($port !== null) $expectedHost .= ':' . $port;
    if (($_SERVER['HTTP_HOST'] ?? '') !== $expectedHost) throw new ApiError(400, 'invalid_host', 'Use the configured application URL.');
    $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if(in_array($path,['/api/training-calendar','/api/weekly-summary'],true)){
        require_once dirname(__DIR__).'/src/Controllers/TrainingController.php';
        TrainingController::dispatch($config,$path==='/api/training-calendar');
    }
    if(preg_match('#^/api/workouts/([1-9][0-9]{0,18})/hr-comparison$#D',$path,$hrRoute)){
        require_once dirname(__DIR__).'/src/Services/HrComparison.php';
        HrComparison::dispatch($config,$hrRoute[1]);
    }
    if($path==='/api/profile') {
        require_once dirname(__DIR__).'/src/Controllers/ProfileController.php';
        ProfileController::dispatch($config);
    }
    if($path==='/api/running-activity') {
        require_once dirname(__DIR__).'/src/Controllers/RunningActivityController.php';
        RunningActivityController::dispatch($config);
    }
    if(preg_match('#^/api/recommendation-history(?:/([1-9][0-9]{0,18}))?$#D',$path,$historyRoute)) {
        require_once dirname(__DIR__).'/src/Controllers/RecommendationHistoryController.php';
        RecommendationHistoryController::dispatch($config,$historyRoute[1]??null);
    }
    if ($path === '/rule-test' && $_SERVER['REQUEST_METHOD'] === 'GET') { header('Location: /#recommendation', true, 302); exit; }
    if (in_array($path, ['/rule-test', '/api/rule-test'], true)) {
        require_once dirname(__DIR__) . '/src/Controllers/RuleTestController.php';
        RuleTestController::dispatch($config, $path);
    }
    if (str_starts_with($path, '/api/polar/')) {
        require_once dirname(__DIR__) . '/src/Controllers/PolarController.php';
        PolarController::dispatch($config, $path);
    }
    if (in_array($path, ['/experimental-demo', '/api/experimental-demo'], true)) {
        require_once dirname(__DIR__) . '/src/Services/ExperimentalDemo.php';
        ExperimentalDemo::dispatch($config, $path);
    }
    if (preg_match('#^/api/(workouts|condition-assessments)(?:/([1-9][0-9]{0,18})(?:/(confirm|reject|finalize|observation-context))?)?$#D', $path, $recordRoute)) {
        AppSession::start($config);
        RecordController::dispatch($config, $recordRoute);
    }
    $routes = ['/api/auth/csrf' => 'GET', '/api/auth/me' => 'GET', '/api/auth/register' => 'POST', '/api/auth/login' => 'POST', '/api/auth/logout' => 'POST'];
    if (!isset($routes[$path])) throw new ApiError(404, 'not_found', 'Endpoint not found.');
    if ($_SERVER['REQUEST_METHOD'] !== $routes[$path]) {
        header('Allow: ' . $routes[$path]);
        throw new ApiError(405, 'method_not_allowed', 'Method not allowed.');
    }
    AppSession::start($config);
    if ($path === '/api/auth/csrf') respond(200, ['data' => ['csrf_token' => $_SESSION['csrf_token']]]);
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        AppSession::checkCsrf($config);
        $body = jsonBody();
    }
    if ($path === '/api/auth/logout') {
        if ($body !== []) throw new ApiError(422, 'validation_failed', 'Logout expects an empty object.');
        AppSession::reset();
        respond(200, ['data' => ['user' => null, 'csrf_token' => $_SESSION['csrf_token']]]);
    }
    if (in_array($path, ['/api/auth/register', '/api/auth/login'], true)) RateLimiter::check($path);
    $auth = new AuthController(new Users(Database::connect($config)));
    match ($path) {
        '/api/auth/register' => $auth->register($body),
        '/api/auth/login' => $auth->login($body),
        '/api/auth/me' => $auth->me(),
    };
} catch (ApiError $e) {
    respond($e->status, ['error' => ['code' => $e->errorCode, 'message' => $e->getMessage(), 'fields' => (object)$e->fields]]);
} catch (Throwable $e) {
    // Do not log request bodies, DB exception messages, credentials or session tokens.
    error_log('FYP2 request failed: ' . get_class($e));
    http_response_code(503);
    header('Content-Type: application/json'); header('Cache-Control: no-store');
    echo '{"error":{"code":"service_unavailable","message":"Service temporarily unavailable.","fields":{}}}';
}
