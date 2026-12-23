<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/Services/RunningActivity.php';
final class RunningActivityController
{
    public static function dispatch(array $config):never
    {
        if($_SERVER['REQUEST_METHOD']!=='GET'){header('Allow: GET');throw new ApiError(405,'method_not_allowed','Activity summaries are read-only.');}
        AppSession::start($config);$db=Database::connect($config);
        $user=isset($_SESSION['user_id'])?(new Users($db))->byId((string)$_SESSION['user_id']):null;
        if(!$user||$user['account_status']!=='active')throw new ApiError(401,'unauthenticated','Sign in to view recorded activity.');
        respond(200,['data'=>(new RunningActivity($db,(string)$user['id']))->summary($_GET)]);
    }
}
