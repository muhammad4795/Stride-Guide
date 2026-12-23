<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/Services/RuleTestAssessment.php';
require_once dirname(__DIR__).'/Services/RecommendationHistory.php';
require_once dirname(__DIR__).'/Polar/PolarMapper.php';

final class RuleTestController
{
    public static function dispatch(array $config,string $path): never
    {
        if(PHP_SAPI!=='cli-server'||($_SERVER['REMOTE_ADDR']??'')!=='127.0.0.1') throw new ApiError(404,'not_found','Not found.');
        if($path==='/rule-test') {
            if($_SERVER['REQUEST_METHOD']!=='GET') throw new ApiError(405,'method_not_allowed','Use GET.');
            header('Content-Type: text/html; charset=utf-8'); header('Cache-Control: no-store');
            header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; connect-src 'self'; base-uri 'none'; frame-ancestors 'none'");
            header('Referrer-Policy: same-origin');
            readfile(dirname(__DIR__,2).'/demo/rule-test.html'); exit;
        }
        AppSession::start($config);
        if(!isset($_SESSION['user_id'])) throw new ApiError(401,'unauthenticated','Sign in on the main website, then reload this page.');
        $db=Database::connect($config); $user=(new Users($db))->byId((string)$_SESSION['user_id']);
        if(!$user||$user['account_status']!=='active') throw new ApiError(401,'unauthenticated','Sign in again.');
        $records=new Records($db,(string)$user['id'],true);
        if($_SERVER['REQUEST_METHOD']==='GET') {
            if(isset($_GET['assessment_context'])) {
                RecordInput::fields($_GET,['assessment_context','workout_id','expected_revision']);
                $id=$_GET['workout_id']??'';$revision=$_GET['expected_revision']??'';
                if(!is_string($id)||!preg_match('/^[1-9][0-9]{0,18}$/D',$id)||!is_string($revision)||!ctype_digit($revision))throw new ApiError(422,'invalid_information','Select a saved reference and revision.');
                $r=$records->find($id);
                respond(200,['data'=>RuleTestAssessment::issue($r,(string)$user['id'],(int)$revision,$_SESSION,new DateTimeImmutable('now',new DateTimeZone('Asia/Kuala_Lumpur')))]);
            }
            $list=$records->listing($_GET);
            $list['items']=array_values(array_filter($list['items'],fn($r)=>in_array($r['source'],['polar','manual'],true)));
            respond(200,['data'=>$list]);
        }
        if($_SERVER['REQUEST_METHOD']!=='POST') throw new ApiError(405,'method_not_allowed','Use GET or POST.');
        AppSession::checkCsrf($config); $b=jsonBody();
        RecordInput::fields($b,['workout_id','expected_revision','sleep_hours','stress_level','context_confirmed','expected_owner','condition_mode','assessment_token']);
        if(($b['expected_owner']??null)!==(string)$user['id']) throw new ApiError(409,'account_changed','Account changed. Reload this page.');
        if(!is_string($b['workout_id']??null)||!preg_match('/^[1-9][0-9]{0,18}$/D',$b['workout_id'])) throw new ApiError(422,'invalid_input','Select a saved workout.');
        if(($config['RECOMMENDATION_HISTORY_ENABLED']??'false')==='true') {
            try {respond(200,['data'=>(new RecommendationHistory($db,(string)$user['id'],Direction::configured($config)))->assess($b,$_SESSION)]);}
            catch(RecommendationSaveFailure $e){respond(503,['error'=>['code'=>'recommendation_save_failed','message'=>$e->getMessage(),'fields'=>(object)[]],'data'=>[...$e->result,'persistence'=>$e->persistence]]);}
        }
        $r=$records->find($b['workout_id']);
        $copy=$_SESSION;
        $result=Direction::configured($config)->apply(RuleTestAssessment::evaluate($b,$r,(string)$user['id'],$copy,new DateTimeImmutable()));
        $fresh=$records->find($b['workout_id']);
        if($fresh!==$r)throw new ApiError(409,'stale_record','Reload the changed run.');
        RuleTestAssessment::evaluate($b,$fresh,(string)$user['id'],$_SESSION,new DateTimeImmutable());
        $result['reference']=$records->present($r);
        $result['persistence']=['state'=>'not_enabled','saved'=>false,'history_id'=>null,'replayed'=>false];
        respond(200,['data'=>$result]);
    }
}
