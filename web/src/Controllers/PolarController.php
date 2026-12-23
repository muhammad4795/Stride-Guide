<?php
declare(strict_types=1);

require_once __DIR__.'/../Polar/PolarSecurity.php';
require_once __DIR__.'/../Polar/PolarClient.php';
require_once __DIR__.'/../Polar/PolarMapper.php';
require_once __DIR__.'/../Polar/PolarStore.php';
require_once __DIR__.'/../Polar/PolarService.php';

final class PolarController
{
    // Only fixed public categories may leave the callback; never exception text or provider values.
    public static function callbackFailureReason(Throwable $error): string
    {
        if (!$error instanceof ApiError) return 'unknown';
        return match ($error->errorCode) {
            'unauthenticated', 'polar_state_invalid' => 'session',
            'polar_consent_declined', 'polar_consent_required' => 'consent',
            'polar_account_conflict' => 'account',
            'polar_network_error' => 'network',
            'polar_dns_error' => 'dns',
            'polar_connect_error' => 'connection',
            'polar_timeout' => 'timeout',
            'polar_tls_error' => 'tls',
            'polar_rate_limited' => 'rate_limit',
            'polar_reauthorize', 'polar_code_invalid' => 'authorization',
            'polar_configuration_required', 'polar_key_invalid', 'polar_private_launch_required', 'polar_unavailable', 'polar_migration_pending' => 'configuration',
            'polar_api_error', 'polar_invalid_response', 'polar_identity_mismatch' => 'provider',
            default => 'unknown',
        };
    }
    public static function dispatch(array $config,string $path): never
    {
        $callback=$path==='/api/polar/callback';
        try { self::run($config,$path); }
        catch(Throwable $e) {
            if(!$callback)throw $e;
            // Callback never renders query values, tokens, exception details or upstream bodies.
            header('Content-Type: text/html; charset=utf-8');header('Cache-Control: no-store');header('Referrer-Policy: no-referrer');
            header("Content-Security-Policy: default-src 'none'; base-uri 'none'; frame-ancestors 'none'");
            header('X-Content-Type-Options: nosniff');
            header('Location: /?polar=connection_failed&reason='.self::callbackFailureReason($e),true,303);exit;
        }
    }
    private static function run(array $config,string $path): never
    {
        $routes=['/api/polar/status'=>'GET','/api/polar/connect'=>'POST','/api/polar/callback'=>'GET','/api/polar/import'=>'POST','/api/polar/disconnect'=>'POST'];
        if(!isset($routes[$path]))throw new ApiError(404,'not_found','Endpoint not found.');
        if($_SERVER['REQUEST_METHOD']!==$routes[$path]){header('Allow: '.$routes[$path]);throw new ApiError(405,'method_not_allowed','Method not allowed.');}
        AppSession::start($config);
        $db=Database::connect($config);$user=isset($_SESSION['user_id'])?(new Users($db))->byId((string)$_SESSION['user_id']):null;
        if(!$user||$user['account_status']!=='active')throw new ApiError(401,'unauthenticated','Sign in to continue.');
        $owner=(string)$user['id'];
        if($_SERVER['REQUEST_METHOD']==='POST'){AppSession::checkCsrf($config);$body=jsonBody();RecordInput::fields($body,$path==='/api/polar/connect'?['consent']:[]);}
        $store=new PolarStore($db);
        try { PolarConfig::ready($config); }
        catch(ApiError $e) {
            if($path==='/api/polar/status')respond(200,['data'=>['available'=>false,'state'=>'unavailable','reason'=>$e->errorCode]]);
            throw $e;
        }
        if(!$store->available()) {
            if($path==='/api/polar/status')respond(200,['data'=>['available'=>false,'state'=>'unavailable','reason'=>'polar_migration_pending']]);
            throw new ApiError(503,'polar_migration_pending','Polar database migration awaits approval and installation.');
        }
        $service=new PolarService($store,new PolarClient($config),new PolarVault($config['POLAR_TOKEN_KEY']));
        if($path==='/api/polar/status')respond(200,['data'=>$service->status($owner)]);
        if($path==='/api/polar/connect') {
            if(($body['consent']??null)!==true)RecordInput::fail('consent','Confirm you want this app to connect to your own Polar account and store workout summaries.');
            respond(200,['data'=>['authorization_url'=>PolarConsent::begin($owner,$config,$_SESSION)]]);
        }
        if($path==='/api/polar/callback') {
            $code=PolarConsent::consume($owner,$_GET,$_SESSION);
            $service->connect($owner,$code);
            header('Cache-Control: no-store');header('Referrer-Policy: no-referrer');header('Location: /?polar=connected',true,303);exit;
        }
        if($path==='/api/polar/disconnect') {
            unset($_SESSION['polar_pending']);$service->disconnect($owner);
            respond(200,['data'=>['state'=>'disconnected','saved_workouts_retained'=>true,'polar_consent_revoked'=>false]]);
        }
        try { respond(200,['data'=>$service->import($owner)]); }
        catch(ApiError $e) { if($e->status===429)header('Retry-After: '.($e->errorCode==='polar_rate_limited'?'900':'60'));throw $e; }
    }
}
