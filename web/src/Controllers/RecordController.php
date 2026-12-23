<?php
declare(strict_types=1);

final class RecordController
{
    public static function dispatch(array $config, array $route): never
    {
        $db=Database::connect($config);
        $user=isset($_SESSION['user_id'])?(new Users($db))->byId((string)$_SESSION['user_id']):null;
        if(!$user||$user['account_status']!=='active') throw new ApiError(401,'unauthenticated','Sign in to continue.');
        $workout=$route[1]==='workouts'; $id=$route[2]??''; $action=$route[3]??'';
        $method=$_SERVER['REQUEST_METHOD'];
        $allowed=$action!==''?($action==='observation-context'?'GET':'POST'):($id===''?'GET, POST':'GET, PATCH');
        if(!in_array($method,explode(', ',$allowed),true)) { header('Allow: '.$allowed); throw new ApiError(405,'method_not_allowed','Method not allowed.'); }
        if(($workout && !in_array($action,['','confirm','reject'],true))||(!$workout&&!in_array($action,['','finalize','observation-context'],true))) throw new ApiError(404,'not_found','Endpoint not found.');
        $records=new Records($db,(string)$user['id'],$workout);
        if($method==='GET') {
            $data=$action==='observation-context'?$records->context($id):($id===''?$records->listing($_GET):['record'=>$records->present($records->find($id))]);
            respond(200,['data'=>$data]);
        }
        AppSession::checkCsrf($config); $body=jsonBody();
        if($id==='') { $data=$records->create($body); respond($data['replayed']?200:201,['data'=>$data]); }
        respond(200,['data'=>['record'=>$records->change($id,$action===''?'edit':$action,$body)]]);
    }
}
