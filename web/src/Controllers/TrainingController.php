<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/Services/TrainingSummary.php';

final class TrainingController
{
    public static function dispatch(array $config,bool $calendar):never
    {
        if($_SERVER['REQUEST_METHOD']!=='GET'){
            header('Allow: GET');
            throw new ApiError(405,'method_not_allowed','Use GET.');
        }
        AppSession::start($config);
        $owner=(string)($_SESSION['user_id']??'');
        session_write_close();
        $db=Database::connect($config);
        $user=$owner?(new Users($db))->byId($owner):null;
        if(!$user||$user['account_status']!=='active')throw new ApiError(401,'unauthenticated','Sign in to continue.');
        $service=new TrainingSummary($db,$owner,$user['created_at']);
        respond(200,['data'=>$calendar?$service->calendar($_GET):$service->weekly($_GET)]);
    }
}
