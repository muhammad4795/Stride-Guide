<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/Validation/ProfileInput.php';
final class ProfileController
{
    public static function dispatch(array $config):never
    {
        $method=$_SERVER['REQUEST_METHOD'];
        if(!in_array($method,['GET','PATCH'],true)){header('Allow: GET, PATCH');throw new ApiError(405,'method_not_allowed','Use GET or PATCH for your profile.');}
        AppSession::start($config);$users=new Users(Database::connect($config));
        $user=isset($_SESSION['user_id'])?$users->byId((string)$_SESSION['user_id']):null;
        if(!$user||$user['account_status']!=='active')throw new ApiError(401,'unauthenticated','Sign in to view your profile.');
        RecordInput::fields($_GET,[]);
        if($method==='PATCH'){
            AppSession::checkCsrf($config);
            $input=ProfileInput::patch(jsonBody());
            $user=$users->updateProfile((string)$user['id'],$input);
        }else $users->requireAgeSchema();
        respond(200,['data'=>['user'=>Users::publicData($user)]]);
    }
}
