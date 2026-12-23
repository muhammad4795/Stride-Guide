<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/Services/RecommendationHistory.php';
final class RecommendationHistoryController
{
    public static function dispatch(array $config,?string $id):never
    {
        if($_SERVER['REQUEST_METHOD']!=='GET'){header('Allow: GET');throw new ApiError(405,'method_not_allowed','History is read-only.');}
        AppSession::start($config);$db=Database::connect($config);
        $user=isset($_SESSION['user_id'])?(new Users($db))->byId((string)$_SESSION['user_id']):null;
        if(!$user||$user['account_status']!=='active')throw new ApiError(401,'unauthenticated','Sign in to view history.');
        if(($config['RECOMMENDATION_HISTORY_ENABLED']??'false')!=='true')throw new ApiError(503,'history_not_enabled','Permanent assessment history is not enabled yet.');
        $history=new RecommendationHistory($db,(string)$user['id']);
        if(!$history->available())throw new ApiError(503,'history_migration_pending','History migration awaits installation.');
        if($id!==null)RecordInput::fields($_GET,[]);
        respond(200,['data'=>$id===null?$history->listing($_GET):$history->detail($id)]);
    }
}
