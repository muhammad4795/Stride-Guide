<?php
declare(strict_types=1);

final class Records
{
    private string $table;
    private array $valueFields;
    public function __construct(private PDO $db, private string $owner, private bool $workout)
    {
        $this->table=$workout?'workouts':'condition_assessments';
        $this->valueFields=$workout?['sport_type','started_at','duration_seconds','average_heart_rate_bpm','exercise_intensity']:['sleep_hours','stress_level'];
    }

    public function find(string $id, bool $lock=false): array
    {
        $q=$this->db->prepare("SELECT * FROM {$this->table} WHERE id=? AND user_id=?".($lock?' FOR UPDATE':''));
        $q->execute([$id,$this->owner]);
        $row=$q->fetch();
        if(!$row) throw new ApiError(404,'not_found','Record not found.');
        return $row;
    }

    public function listing(array $query): array
    {
        RecordInput::fields($query,$this->workout ? ['page','limit','review_status'] : ['page','limit']);
        $page=$query['page']??'1'; $limit=$query['limit']??'20';
        if(!is_string($page)||!ctype_digit($page)||(int)$page<1||(int)$page>100000) RecordInput::fail('page','Use a page from 1 to 100000.');
        if(!is_string($limit)||!ctype_digit($limit)||(int)$limit<1||(int)$limit>100) RecordInput::fail('limit','Use a limit from 1 to 100.');
        $offset=((int)$page-1)*(int)$limit; $limit=(int)$limit;
        $order=$this->workout?'started_at DESC, id DESC':'recorded_at DESC, id DESC';
        $where = 'user_id=?';
        $parameters = [$this->owner];
        if (array_key_exists('review_status', $query)) {
            if ($query['review_status'] !== 'pending') RecordInput::fail('review_status', 'Use pending to list runs that need review.');
            $where .= ' AND review_status=?';
            $parameters[] = 'pending';
        }
        $q=$this->db->prepare("SELECT * FROM {$this->table} WHERE $where ORDER BY $order LIMIT $limit OFFSET $offset"); $q->execute($parameters);
        $count=$this->db->prepare("SELECT COUNT(*) FROM {$this->table} WHERE $where"); $count->execute($parameters);
        return ['items'=>array_map([$this,'present'],$q->fetchAll()),'page'=>(int)$page,'limit'=>$limit,'total'=>(int)$count->fetchColumn()];
    }

    private function intensity(array &$values, array $body, ?array $old): void
    {
        $boundaryChanged=false;
        if($old) foreach(['started_at','duration_seconds','sport_type'] as $k) {
            if(!array_key_exists($k,$values)) continue;
            $same=($values[$k]===null||$old[$k]===null)?$values[$k]===$old[$k]:
                ($k==='duration_seconds'?(float)$values[$k]===(float)$old[$k]:(string)$values[$k]===(string)$old[$k]);
            if(!$same) $boundaryChanged=true;
        }
        if($boundaryChanged&&!array_key_exists('exercise_intensity',$values)) $values['exercise_intensity']=null;
        if(!array_key_exists('exercise_intensity',$values)) return;
        if($values['exercise_intensity']===null) {
            $values['intensity_rated_at']=$values['intensity_method_version']=null; return;
        }
        if(($body['session_completed']??null)!==true) RecordInput::fail('session_completed','Confirm this is a finished run before rating its whole-session effort.');
        $start=array_key_exists('started_at',$values)?$values['started_at']:($old['started_at']??null);
        if($start===null) RecordInput::fail('started_at','Select the completed run start before rating intensity.');
        // Explicit corrections preserve original rating time; a changed run boundary needs a fresh rating.
        $values['intensity_rated_at']=(!$boundaryChanged && $old && $old['exercise_intensity']!==null && $old['intensity_rated_at']!==null)?$old['intensity_rated_at']:date('Y-m-d H:i:s');
        $values['intensity_method_version']='SG-intensity-global-3-v0.1';
    }

    public function create(array $body): array
    {
        RecordInput::fields($body,array_merge($this->valueFields,['client_request_id'], $this->workout?['session_completed']:[]));
        $key=RecordInput::uuid($body['client_request_id']??null);
        $canonical=$body; ksort($canonical); $hash=hash('sha256',json_encode($canonical,JSON_THROW_ON_ERROR));
        $q=$this->db->prepare("SELECT * FROM {$this->table} WHERE user_id=? AND create_request_id=?");
        $q->execute([$this->owner,$key]);
        if($old=$q->fetch()) return $this->replay($old,$hash);
        $values=RecordInput::values($body,$this->workout);
        if($this->workout) { $this->intensity($values,$body,null); $values['source']='manual'; }
        $values['user_id']=$this->owner; $values['create_request_id']=$key; $values['create_request_hash']=$hash;
        $columns=implode(',',array_keys($values)); $marks=implode(',',array_fill(0,count($values),'?'));
        try { $q=$this->db->prepare("INSERT INTO {$this->table} ($columns) VALUES ($marks)"); $q->execute(array_values($values)); }
        catch(PDOException $e) {
            if(($e->errorInfo[1]??0)!==1062) throw $e;
            $q=$this->db->prepare("SELECT * FROM {$this->table} WHERE user_id=? AND create_request_id=?"); $q->execute([$this->owner,$key]);
            $old=$q->fetch(); if(!$old) throw $e;
            return $this->replay($old,$hash);
        }
        return ['record'=>$this->present($this->find($this->db->lastInsertId())),'replayed'=>false];
    }
    private function replay(array $old,string $hash): array
    {
        if(!hash_equals($old['create_request_hash'],$hash)) throw new ApiError(409,'request_id_conflict','This create ID already belongs to different input.');
        return ['record'=>$this->present($old),'replayed'=>true];
    }

    public function change(string $id, string $action, array $body): array
    {
        $allowed= match($action) {
            'edit'=>array_merge($this->valueFields,['expected_revision'],$this->workout?['session_completed']:['correction']),
            'confirm','reject'=>['expected_revision'],
            'finalize'=>['expected_revision','stress_level','observation_token'],
            default=>throw new ApiError(404,'not_found','Endpoint not found.')
        };
        RecordInput::fields($body,$allowed); $expected=RecordInput::revision($body);
        $this->db->beginTransaction();
        try {
            $old=$this->find($id,true);
            if((int)$old['revision']!==$expected) throw new ApiError(409,'revision_conflict','Reload the saved record before applying your changes.',['expected_revision'=>(string)$old['revision']]);
            $values=[];
            if($action==='edit') {
                $values=RecordInput::values($body,$this->workout);
                if(!$values) RecordInput::fail('body','Supply at least one editable field.');
                if($this->workout) {
                    $this->intensity($values,$body,$old);
                    $values['review_status']='pending'; $values['confirmed_at']=null;
                } else {
                    if($old['assessment_status']==='recorded' && ($body['correction']??null)!==true) RecordInput::fail('correction','Mark this as a correction; create a new assessment for a new observation.');
                    if($old['assessment_status']==='recorded' && $old['stress_level']===null && ($values['stress_level']??null)!==null) RecordInput::fail('stress_level','Create a new assessment for a new stress observation.');
                    if(array_key_exists('stress_level',$values)&&$values['stress_level']===null) $values+=['stress_observed_at'=>null,'stress_method_version'=>null];
                    $merged=array_replace($old,$values);
                    if($merged['stress_level']===null&&$merged['sleep_hours']===null) $values+=['assessment_status'=>'draft','finalized_at'=>null];
                }
            } elseif($this->workout) {
                if($old['review_status']!=='pending') throw new ApiError(409,'invalid_transition','Only pending workouts can be confirmed or rejected.');
                // Review is explicitly independent of condition records and prediction eligibility.
                $values=['review_status'=>$action==='confirm'?'confirmed':'rejected','confirmed_at'=>$action==='confirm'?date('Y-m-d H:i:s'):null];
            } else {
                if($old['assessment_status']!=='draft') throw new ApiError(409,'invalid_transition','Already recorded; use a correction or create a new assessment.');
                if(!array_key_exists('stress_level',$body)) RecordInput::fail('stress_level','Explicitly reconfirm an integer or null to skip.');
                $values=RecordInput::values(['stress_level'=>$body['stress_level']],false);
                if($values['stress_level']===null && $old['sleep_hours']===null) RecordInput::fail('body','Keep this empty record as a draft, or enter a measurement.');
                $values['stress_observed_at']=$values['stress_method_version']=null;
                if($values['stress_level']!==null) {
                    $values['stress_observed_at']=ObservationContext::validate($body['observation_token']??null,$this->owner,$id,$expected);
                    $values['stress_method_version']='SG-stress-today-so-far-v0.1';
                }
                $values['assessment_status']='recorded'; $values['finalized_at']=date('Y-m-d H:i:s');
            }
            $values['revision']=$expected+1;
            $assignments=implode(',',array_map(fn($k)=>"$k=?",array_keys($values)));
            $q=$this->db->prepare("UPDATE {$this->table} SET $assignments WHERE id=? AND user_id=?");
            $q->execute([...array_values($values),$id,$this->owner]);
            $row=$this->find($id); $this->db->commit(); return $this->present($row);
        } catch(Throwable $e) { if($this->db->inTransaction()) $this->db->rollBack(); throw $e; }
    }

    public function context(string $id): array
    {
        $row=$this->find($id);
        if($row['assessment_status']!=='draft') throw new ApiError(409,'invalid_transition','Create a new assessment for a new observation.');
        return ObservationContext::issue($this->owner,$id,(int)$row['revision']);
    }

    public function present(array $row): array
    {
        unset($row['create_request_hash'],$row['user_id']);
        $row['id']=(string)$row['id']; $row['revision']=(int)$row['revision'];
        foreach(['duration_seconds','average_heart_rate_bpm','sleep_hours'] as $k) if(isset($row[$k])) $row[$k]=(float)$row[$k];
        if(isset($row['stress_level'])) $row['stress_level']=(int)$row['stress_level'];
        foreach($row as $k=>$v) if(str_ends_with($k,'_at')&&$v!==null) $row[$k]=(new DateTimeImmutable($v))->format('Y-m-d\TH:i:s.uP');
        $row['prediction_available']=false;
        if($this->workout && ($row['source']??'')==='polar') {
            require_once __DIR__.'/../Polar/PolarStore.php';
            $row['import_provenance']=(new PolarStore($this->db))->provenance($this->owner,(string)$row['id']);
        }
        return $row;
    }
}
