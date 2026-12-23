<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/Polar/PolarMapper.php';

final class HrComparison
{
    public function __construct(private PDO $db,private string $owner){}

    public static function dispatch(array $config,string $id):never
    {
        if($_SERVER['REQUEST_METHOD']!=='GET'){
            header('Allow: GET');
            throw new ApiError(405,'method_not_allowed','Use GET.');
        }
        AppSession::start($config);
        $owner=(string)($_SESSION['user_id']??'');
        session_write_close();
        $db=Database::connect($config);
        if(!$owner||((new Users($db))->byId($owner)['account_status']??null)!=='active')
            throw new ApiError(401,'unauthenticated','Sign in again.');
        RecordInput::fields($_GET,['revision']);
        $rev=$_GET['revision']??null;
        if(!is_string($rev)||!preg_match('/^[1-9][0-9]{0,9}$/D',$rev))
            RecordInput::fail('revision','Supply the current run revision.');
        respond(200,['data'=>(new self($db,$owner))->read($id,(int)$rev)]);
    }

    private static function subtype(array $r):?string
    {
        if(!in_array($r['source'],['manual','polar'],true))return null;
        if($r['source']==='manual'&&$r['sport_type']==='running')return 'unknown';
        $sport=PolarMapper::runningSport(['sport'=>$r['sport_type']]);
        return $sport==='RUNNING'?'unknown':$sport;
    }
    private static function positive(mixed $v):?float
    {return is_numeric($v)&&is_finite((float)$v)&&$v>0?(float)$v:null;}

    public function read(string $id,int $revision):array
    {
        $this->db->beginTransaction();
        try{
            $r=(new Records($this->db,$this->owner,true))->find($id);
            if((int)$r['revision']!==$revision)throw new ApiError(409,'stale_record','Reload the run.');
            if($r['review_status']!=='confirmed'||self::subtype($r)===null)
                throw new ApiError(422,'reference_context_limitation','Select a confirmed running record.');
            $out=$this->compare($r);
            $this->db->commit();
            return $out;
        }catch(Throwable $e){
            if($this->db->inTransaction())$this->db->rollBack();
            throw $e;
        }
    }

    private function compare(array $r):array
    {
        $now=new DateTimeImmutable('now',new DateTimeZone('Asia/Kuala_Lumpur'));
        $hr=self::positive($r['average_heart_rate_bpm']);
        $seconds=self::positive($r['duration_seconds']);
        $effort=in_array($r['exercise_intensity'],['Low','Medium','High'],true)?$r['exercise_intensity']:null;
        $out=['version'=>'hr_context_v1','state'=>'insufficient_reference','workout_id'=>(string)$r['id'],
            'revision'=>(int)$r['revision'],'computed_at'=>$now->format('c'),'selected_bpm'=>$hr,
            'intensity'=>$effort,'source'=>$r['source'],'subtype'=>self::subtype($r),
            'window'=>null,'duration_band_seconds'=>null,'count'=>null,'observations'=>[],
            'baseline_bpm'=>null,'signed_bpm'=>null,'signed_pct'=>null,'range_bpm'=>null];
        if(!$r['started_at']||$r['started_at']>$now->format('Y-m-d H:i:s.u'))return $out;
        $day=DateTimeImmutable::createFromFormat('!Y-m-d',substr($r['started_at'],0,10),$now->getTimezone());
        if(!$day||$day->format('Y-m-d')!==substr($r['started_at'],0,10))return $out;
        $out['window']=['from'=>$day->modify('-90 days')->format('Y-m-d'),'to_exclusive'=>$day->format('Y-m-d')];
        if(!$seconds||!$effort)return $out;
        // Stored DECIMAL(12,3). Compare rational endpoints in integer milliseconds.
        $ms=(int)round($seconds*1000);
        $out['duration_band_seconds']=['min'=>$ms*4/5000,'max'=>$ms*6/5000];
        if(!$hr){$out['state']='missing_hr';return $out;}
        $q=$this->db->prepare("SELECT id,started_at,source,sport_type,exercise_intensity,duration_seconds,average_heart_rate_bpm
            FROM workouts WHERE user_id=? AND review_status='confirmed' AND started_at>=? AND started_at<?
            AND id<>? AND source=? AND exercise_intensity=? ORDER BY started_at,id");
        $q->execute([$this->owner,...array_values($out['window']),$r['id'],$r['source'],$effort]);
        $seen=[];
        while($row=$q->fetch()){
            $bpm=self::positive($row['average_heart_rate_bpm']);
            $duration=self::positive($row['duration_seconds']);
            if(!$bpm||!$duration||isset($seen[$row['id']])||self::subtype($row)!==$out['subtype']||
                $row['source']!==$r['source']||$row['exercise_intensity']!==$effort)continue;
            $scaled=(int)round($duration*1000)*5;
            if($scaled<$ms*4||$scaled>$ms*6)continue;
            $seen[$row['id']]=true;
            $out['observations'][]=['date'=>substr($row['started_at'],0,10),'seconds'=>$duration,'bpm'=>$bpm];
        }
        $n=$out['count']=count($out['observations']);
        $out['state']=$n===0?'no_matches':($n<3?'limited':'ready');
        if($n>=3){
            $values=array_column($out['observations'],'bpm');sort($values,SORT_NUMERIC);
            $base=($values[intdiv($n-1,2)]+$values[intdiv($n,2)])/2;
            $out['baseline_bpm']=$base;
            $out['signed_bpm']=$hr-$base;
            $out['signed_pct']=100*($hr-$base)/$base;
            $out['range_bpm']=['min'=>$values[0],'max'=>$values[$n-1]];
        }
        return $out;
    }
}
