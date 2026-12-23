<?php
declare(strict_types=1);
require_once __DIR__.'/RuleTestAssessment.php';
require_once __DIR__.'/Direction.php';

final class RecommendationSaveFailure extends RuntimeException
{
    public function __construct(public array $result,public array $persistence)
    {parent::__construct('The assessment could not be confirmed saved. Retry the exact original request; do not prepare a new cutoff for this retry.');}
}

final class RecommendationHistory
{
    public function __construct(private PDO $db,private string $owner,private Direction $engine=new Direction()){}
    public function available():bool
    {try{$this->db->query('SELECT id FROM recommendation_assessments WHERE 1=0');return true;}catch(PDOException){return false;}}
    private function present(array $r,bool $replayed=false):array
    {
        $result=json_decode($r['result_snapshot'],true,64,JSON_THROW_ON_ERROR);
        $result['persistence']=['state'=>'saved','saved'=>true,'history_id'=>(string)$r['id'],'replayed'=>$replayed];
        return $result;
    }
    public function assess(array $body,array &$session,?DateTimeImmutable $now=null):array
    {
        if(($body['expected_owner']??null)!==$this->owner)throw new ApiError(409,'account_changed','Account changed. Reload this page.');
        $token=$body['assessment_token']??null;
        if(!is_string($token)||!preg_match('/^[a-f0-9]{48}$/D',$token))throw new ApiError(409,'assessment_context_expired','Prepare a valid assessment cutoff.');
        if(!$this->available())throw new ApiError(503,'history_migration_pending','Recommendation history is not installed. No result was saved.');
        $key=hash('sha256',$token);$canonical=$body;unset($canonical['assessment_token']);ksort($canonical);
        $hash=hash('sha256',json_encode($canonical,JSON_THROW_ON_ERROR));
        $records=new Records($this->db,$this->owner,true);$result=[];$commitAttempted=false;
        try {
            $q=$this->db->prepare('SELECT * FROM recommendation_assessments WHERE user_id=? AND assessment_key=?');
            $q->execute([$this->owner,$key]);
            if(!$q->fetch()){
                $pre=$records->find($body['workout_id']);
                $copy=$session;
                $policy=RuleTestAssessment::evaluate($body,$pre,$this->owner,$copy,$now??new DateTimeImmutable());
                $candidate=$this->engine->apply($policy);
            }
            $this->db->beginTransaction();
            // Same-owner requests (including another browser session) serialize before lookup.
            $lock=$this->db->prepare('SELECT account_status FROM users WHERE id=? FOR UPDATE');$lock->execute([$this->owner]);
            if($lock->fetchColumn()!=='active')throw new ApiError(401,'unauthenticated','Sign in again.');
            $q=$this->db->prepare('SELECT * FROM recommendation_assessments WHERE user_id=? AND assessment_key=?');$q->execute([$this->owner,$key]);
            if($saved=$q->fetch()){
                if(!hash_equals($saved['request_hash'],$hash))throw new ApiError(409,'assessment_retry_conflict','This assessment was saved with a different request. Retry the original body or deliberately prepare a new assessment.');
                $this->db->commit();
                if(($session['rule_test_assessment']['token']??null)===$token)unset($session['rule_test_assessment']);
                return $this->present($saved,true); // Replay original snapshot; never re-evaluate an edited run.
            }
            $row=$records->find($body['workout_id'],true);
            $copy=$session;$now??=new DateTimeImmutable('now',new DateTimeZone('Asia/Kuala_Lumpur'));
            $checked=RuleTestAssessment::evaluate($body,$row,$this->owner,$copy,$now);
            if(!isset($candidate)||$pre!==$row)throw new ApiError(409,'stale_record','Reload the changed run.');
            $result=$candidate;
            $result['temporary_condition']=$checked['temporary_condition'];
            // Explicit immutable reference fields: no live join used when reading history.
            $result['reference']=array_intersect_key($records->present($row),array_flip([
                'id','revision','source','sport_type','started_at','duration_seconds','exercise_intensity',
                'average_heart_rate_bpm','review_status','confirmed_at','intensity_rated_at','intensity_method_version'
            ]));
            $columns=['user_id','reference_workout_id','reference_revision','assessment_key','request_hash','assessed_at','observed_at','policy_version','matched_rule','direction','experimental_status','affected_dimensions','explanation','result_snapshot'];
            $values=[$this->owner,$row['id'],$row['revision'],$key,$hash,$now->format('Y-m-d H:i:s.u'),
                (new DateTimeImmutable($result['temporary_condition']['observed_at']))->setTimezone(new DateTimeZone('Asia/Kuala_Lumpur'))->format('Y-m-d H:i:s.u'),
                $result['policy_version'],$result['rule'],$result['direction'],$result['status'],json_encode($result['affected_dimensions'],JSON_THROW_ON_ERROR),$result['explanation'],json_encode($result,JSON_THROW_ON_ERROR)];
            $q=$this->db->prepare('INSERT INTO recommendation_assessments('.implode(',',$columns).') VALUES('.implode(',',array_fill(0,count($columns),'?')).')');$q->execute($values);
            $id=$this->db->lastInsertId();$commitAttempted=true;$this->db->commit();
            $session=$copy; // Only consume the cutoff after durable commit.
            $result['persistence']=['state'=>'saved','saved'=>true,'history_id'=>(string)$id,'replayed'=>false];
            return $result;
        }catch(Throwable $e){
            try{if($this->db->inTransaction())$this->db->rollBack();}catch(Throwable){}
            if($e instanceof ApiError)throw $e;
            // Do not leak SQL, credentials or raw exception bodies.
            if($result)throw new RecommendationSaveFailure($result,['state'=>$commitAttempted?'unknown':'unsaved','saved'=>$commitAttempted?null:false,'history_id'=>null,'replayed'=>false,'retry_same_request'=>true]);
            throw new ApiError(503,'history_unavailable','History service unavailable. Retry the same request safely.');
        }
    }
    public function detail(string $id):array
    {
        $q=$this->db->prepare('SELECT * FROM recommendation_assessments WHERE id=? AND user_id=?');$q->execute([$id,$this->owner]);
        $row=$q->fetch();if(!$row)throw new ApiError(404,'not_found','Assessment not found.');return $this->present($row);
    }
    public function listing(array $query):array
    {
        RecordInput::fields($query,['page','limit','date_from','date_to']);
        $page=$query['page']??'1';$limit=$query['limit']??'20';
        if(!is_string($page)||!ctype_digit($page)||(int)$page<1||(int)$page>100000)RecordInput::fail('page','Use 1–100000.');
        if(!is_string($limit)||!ctype_digit($limit)||(int)$limit<1||(int)$limit>100)RecordInput::fail('limit','Use 1–100.');
        $where='user_id=?';$args=[$this->owner];$dates=[];
        foreach(['date_from','date_to'] as $field)if(isset($query[$field])){
            $v=$query[$field];$d=is_string($v)?DateTimeImmutable::createFromFormat('!Y-m-d',$v,new DateTimeZone('Asia/Kuala_Lumpur')):false;
            if(!$d||$d->format('Y-m-d')!==$v||$v<'1000-01-01'||$v>'9998-12-31')RecordInput::fail($field,'Use a valid YYYY-MM-DD date.');
            $dates[$field]=$v;$where.=$field==='date_from'?' AND assessed_at>=?':' AND assessed_at<?';
            $args[]=$field==='date_from'?$v.' 00:00:00':$d->modify('+1 day')->format('Y-m-d').' 00:00:00';
        }
        if(isset($dates['date_from'],$dates['date_to'])&&$dates['date_from']>$dates['date_to'])RecordInput::fail('date_to','End date must not precede start date.');
        $counts=['Increase'=>0,'Maintain'=>0,'Reduce'=>0];
        // Consistent count/page snapshot under concurrent inserts.
        $this->db->beginTransaction();
        try{
            $q=$this->db->prepare("SELECT direction,COUNT(*) total FROM recommendation_assessments WHERE $where GROUP BY direction");$q->execute($args);
            foreach($q->fetchAll() as $r)$counts[$r['direction']]=(int)$r['total'];
            $offset=((int)$page-1)*(int)$limit;$lim=(int)$limit;
            $q=$this->db->prepare("SELECT id,assessed_at,observed_at,policy_version,matched_rule,direction,experimental_status,affected_dimensions,explanation,reference_workout_id,reference_revision FROM recommendation_assessments WHERE $where ORDER BY assessed_at DESC,id DESC LIMIT $lim OFFSET $offset");$q->execute($args);$items=$q->fetchAll();
            $this->db->commit();
        }catch(Throwable $e){if($this->db->inTransaction())$this->db->rollBack();throw $e;}
        foreach($items as &$r){$r['id']=(string)$r['id'];$r['reference_workout_id']=(string)$r['reference_workout_id'];$r['reference_revision']=(int)$r['reference_revision'];$r['affected_dimensions']=json_decode($r['affected_dimensions'],true);foreach(['assessed_at','observed_at'] as $k)$r[$k]=(new DateTimeImmutable($r[$k],new DateTimeZone('Asia/Kuala_Lumpur')))->format('Y-m-d\TH:i:s.uP');}unset($r);
        return ['items'=>$items,'page'=>(int)$page,'limit'=>$lim,'total'=>array_sum($counts),'summary'=>$counts,'filters'=>$dates,'timezone'=>'Asia/Kuala_Lumpur'];
    }
}
