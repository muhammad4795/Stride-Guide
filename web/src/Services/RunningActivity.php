<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/Repositories/TrainingRecords.php';

final class RunningActivity
{
    public function __construct(private PDO $db,private string $owner){}

    public function summary(array $query):array
    {
        RecordInput::fields($query,['date_from','date_to']);
        $tz=new DateTimeZone('Asia/Kuala_Lumpur');$dates=[];
        foreach(['date_from','date_to'] as $field){
            $v=$query[$field]??null;
            $d=is_string($v)&&preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2}$/D',$v)?DateTimeImmutable::createFromFormat('!Y-m-d',$v,$tz):false;
            if(!$d||$d->format('Y-m-d')!==$v||$v<'1000-01-01'||$v>'9998-12-31')RecordInput::fail($field,'Provide a valid YYYY-MM-DD date.');
            $dates[$field]=$d;
        }
        [$from,$to]=[$dates['date_from'],$dates['date_to']];
        if($to<$from)RecordInput::fail('date_to','End date must not precede start date.');
        if((int)$from->diff($to)->days>365)RecordInput::fail('date_to','Select at most 366 inclusive days.');
        $rows=(new TrainingRecords($this->db,$this->owner))->runs($from->format('Y-m-d'),$to->modify('+1 day')->format('Y-m-d'));
        // One SELECT gives totals, weeks and timeline the same record snapshot.
        $weeks=[];$items=[];$total=self::bucket();
        $monday=$from->modify('-'.((int)$from->format('N')-1).' days');
        for($w=$monday;$w<=$to;$w=$w->modify('+7 days')){
            $end=$w->modify('+6 days');$startIncluded=max($w,$from);$endIncluded=min($end,$to);
            $weeks[$w->format('Y-m-d')]=[
                'week_start'=>$w->format('Y-m-d'),'week_end'=>$end->format('Y-m-d'),
                'included_from'=>$startIncluded->format('Y-m-d'),'included_to'=>$endIncluded->format('Y-m-d'),
                'partial_week'=>$w<$from||$end>$to,
            ]+self::bucket();
        }
        foreach($rows as $r){
            $start=new DateTimeImmutable($r['started_at'],$tz);
            $key=$start->modify('-'.((int)$start->format('N')-1).' days')->format('Y-m-d');
            // DECIMAL(12,3) is summed as integer milliseconds, avoiding float drift.
            $ms=$r['duration_seconds']===null?null:(int)round((float)$r['duration_seconds']*1000);
            if($ms!==null&&$ms<0)$ms=null;
            foreach([&$total,&$weeks[$key]] as &$b){
                $b['total_runs']++;$b['sources'][$r['source']]++;
                if($ms===null)$b['runs_without_duration']++;
                else{$b['runs_with_duration']++;$b['_milliseconds']+=$ms;}
            }unset($b);
            $items[]=['id'=>(string)$r['id'],'revision'=>(int)$r['revision'],'source'=>$r['source'],'sport_type'=>$r['sport_type'],
                'started_at'=>$start->format('Y-m-d\TH:i:s.uP'),'run_date'=>$start->format('Y-m-d'),
                'duration_seconds'=>$ms===null?null:$ms/1000];
        }
        foreach($weeks as &$week)$week=self::finish($week);unset($week);
        return ['status'=>'available','timezone'=>'Asia/Kuala_Lumpur','date_basis'=>'run_start','week_definition'=>'Monday-Sunday',
            'filters'=>$query,'summary'=>self::finish($total),'weeks'=>array_values($weeks),'items'=>$items];
    }
    private static function bucket():array
    {return ['total_runs'=>0,'runs_with_duration'=>0,'runs_without_duration'=>0,'sources'=>['manual'=>0,'polar'=>0],'_milliseconds'=>0];}
    private static function finish(array $b):array
    {
        $b['total_duration_seconds']=$b['total_runs']>0&&$b['runs_with_duration']===0?null:$b['_milliseconds']/1000;
        $b['duration_status']=$b['runs_without_duration']===0?'complete':($b['runs_with_duration']===0?'unavailable':'partial');
        unset($b['_milliseconds']);return $b;
    }
}
