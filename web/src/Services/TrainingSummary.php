<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/Repositories/TrainingRecords.php';
require_once dirname(__DIR__).'/Validation/TrainingPeriod.php';

final class TrainingSummary
{
    private TrainingRecords $records;
    private DateTimeImmutable $now;
    private const LEVELS=['Low','Medium','High'];

    public function __construct(private PDO $db,string $owner,private string $createdAt,?DateTimeImmutable $now=null)
    {
        $this->records=new TrainingRecords($db,$owner);
        $this->now=($now??new DateTimeImmutable())->setTimezone(new DateTimeZone('Asia/Kuala_Lumpur'));
    }

    private static function stamp(DateTimeImmutable $d):string{return $d->format('Y-m-d H:i:s.u');}
    private static function iso(DateTimeImmutable $d):string{return $d->format('Y-m-d\TH:i:s.uP');}

    private function item(array $r):array
    {
        $start=new DateTimeImmutable($r['started_at'],$this->now->getTimezone());
        $hr=$r['average_heart_rate_bpm'];
        return ['id'=>(string)$r['id'],'revision'=>(int)$r['revision'],'run_date'=>$start->format('Y-m-d'),
            'started_at'=>self::iso($start),'source'=>$r['source'],'sport_type'=>$r['sport_type'],
            'review_status'=>$r['review_status'],'duration_seconds'=>$r['duration_seconds']>=0&&$r['duration_seconds']!==null?(float)$r['duration_seconds']:null,
            'exercise_intensity'=>in_array($r['exercise_intensity'],self::LEVELS,true)?$r['exercise_intensity']:null,
            'average_heart_rate_bpm'=>is_numeric($hr)&&$hr>0?(float)$hr:null];
    }

    private function runs(DateTimeImmutable $from,DateTimeImmutable $until):array
    {
        if($until<=$from)return [];
        return array_map($this->item(...),$this->records->runs(self::stamp($from),self::stamp($until)));
    }

    private static function durations(array $runs):array
    {
        $ms=[];
        foreach($runs as $r)if($r['duration_seconds']!==null)$ms[]=(int)round($r['duration_seconds']*1000);
        $n=count($ms);
        return ['total_runs'=>count($runs),'runs_with_duration'=>$n,
            'total_duration_seconds'=>$runs&&!$n?null:array_sum($ms)/1000,
            'duration_status'=>$n===count($runs)?'complete':($n?'partial':'unavailable')];
    }

    private static function days(DateTimeImmutable $start,int $length,array $runs,DateTimeImmutable $until,bool $details):array
    {
        $groups=[];$days=[];
        foreach($runs as $r)$groups[$r['run_date']][]=$r;
        for($i=0;$i<$length;$i++){
            $date=$start->modify("+$i days");
            $key=$date->format('Y-m-d');
            $items=$groups[$key]??[];
            $coverage=$date>=$until?'outside':($date->modify('+1 day')>$until?'partial':'full');
            $stats=self::durations($items);
            if($coverage==='outside')$stats=array_fill_keys(array_keys($stats),null);
            $days[]=['date'=>$key,'coverage'=>$coverage]+$stats+($details?['items'=>$items]:[]);
        }
        return $days;
    }

    private function header():array
    {
        return ['status'=>'available','timezone'=>'Asia/Kuala_Lumpur','computed_at'=>self::iso($this->now)];
    }

    public function calendar(array $query):array
    {
        $start=TrainingPeriod::start($query,true,$this->now);
        $next=$start->modify('+1 month');
        $until=min($next,$this->now->modify('+1 microsecond'));
        $runs=$this->runs($start,$until);
        return $this->header()+['month'=>$start->format('Y-m'),
            'previous_month'=>$start->format('Y-m')==='1001-01'?null:$start->modify('-1 month')->format('Y-m'),
            'next_month'=>$start->format('Y-m')==='9998-12'?null:$next->format('Y-m'),
            'total_runs'=>count($runs),'days'=>self::days($start,(int)$start->format('t'),$runs,$until,true)];
    }

    private function period(DateTimeImmutable $start,DateTimeImmutable $until):array
    {
        $runs=$this->runs($start,$until);
        $stats=self::durations($runs);
        $hr=[];$durations=[];$levels=array_fill_keys(self::LEVELS,0);
        foreach($runs as $r){
            if($r['duration_seconds']!==null)$durations[]=$r['duration_seconds'];
            if($r['average_heart_rate_bpm']!==null)$hr[]=(int)round($r['average_heart_rate_bpm']*1000);
            if($r['exercise_intensity']!==null)$levels[$r['exercise_intensity']]++;
        }
        $rated=array_sum($levels);
        $distribution=[];
        foreach($levels as $level=>$count)$distribution[$level]=['count'=>$count,'pct'=>$rated?100*$count/$rated:null];
        return ['week_start'=>$start->format('Y-m-d'),'week_end'=>$start->modify('+6 days')->format('Y-m-d'),
            'until_exclusive'=>self::iso($until),'predates_account'=>self::stamp($start)<$this->createdAt]+$stats+[
            'average_duration_seconds'=>$durations?$stats['total_duration_seconds']/count($durations):null,
            'longest_duration_seconds'=>$durations?max($durations):null,
            'runs_with_hr'=>count($hr),'average_hr_bpm'=>$hr?array_sum($hr)/1000/count($hr):null,
            'active_days'=>count(array_unique(array_column($runs,'run_date'))),
            'rated_runs'=>$rated,'intensity'=>$distribution,'days'=>self::days($start,7,$runs,$until,false),
            'recommendations'=>$this->records->directions(self::stamp($start),self::stamp($until))];
    }

    private static function change($a,$b,bool $valid):array
    {
        $delta=$valid&&$a!==null&&$b!==null?$a-$b:null;
        return ['difference'=>$delta,'change_pct'=>$delta!==null&&$b>0?100*$delta/$b:null];
    }

    private static function compare(array $a,array $b):array
    {
        $both=$a['total_runs']>0&&$b['total_runs']>0;
        $covered=!$a['predates_account']&&!$b['predates_account'];
        $out=[];
        foreach(['total_runs','active_days'] as $k){
            $out[$k]=self::change($a[$k],$b[$k],true);
            if(!$both||!$covered)$out[$k]['change_pct']=null;
        }
        $valid=$both&&$covered&&$a['duration_status']==='complete'&&$b['duration_status']==='complete';
        foreach(['total_duration_seconds','average_duration_seconds'] as $k)$out[$k]=self::change($a[$k],$b[$k],$valid);
        $out['average_hr_bpm']=self::change($a['average_hr_bpm'],$b['average_hr_bpm'],
            $both&&$covered&&$a['runs_with_hr']===$a['total_runs']&&$b['runs_with_hr']===$b['total_runs']);
        $rated=$both&&$covered&&$a['rated_runs']===$a['total_runs']&&$b['rated_runs']===$b['total_runs'];
        foreach(self::LEVELS as $level){
            $x=$a['intensity'][$level];$y=$b['intensity'][$level];
            $out['intensity'][$level]=self::change($x['count'],$y['count'],$rated)+[
                'percentage_points'=>$rated?$x['pct']-$y['pct']:null,
                'share_change_pct'=>$rated&&$y['pct']>0?100*($x['pct']-$y['pct'])/$y['pct']:null];
        }
        return $out;
    }

    private static function insights(array $a,array $changes):array
    {
        if(!$a['total_runs'])return [['id'=>'no_recorded_runs','count'=>0]];
        $out=[['id'=>'active_days','count'=>$a['active_days']]];
        if($changes['total_runs']['change_pct']!==null)
            $out[]=['id'=>'run_count_difference','count'=>$changes['total_runs']['difference']];
        if($changes['total_duration_seconds']['change_pct']!==null)
            $out[]=['id'=>'duration_change','pct'=>$changes['total_duration_seconds']['change_pct']];
        if($a['longest_duration_seconds']!==null)
            $out[]=['id'=>'longest_known_run','seconds'=>$a['longest_duration_seconds']];
        foreach($a['intensity'] as $level=>$x)if($x['count'])
            $out[]=['id'=>'rated_share','level'=>$level,'rated_runs'=>$a['rated_runs']]+$x;
        return $out;
    }

    public function weekly(array $query):array
    {
        $start=TrainingPeriod::start($query,false,$this->now);
        $end=$start->modify('+7 days');
        $until=min($end,$this->now->modify('+1 microsecond'));
        $this->db->beginTransaction();
        try{
            $a=$this->period($start,$until);
            $b=$this->period($start->modify('-7 days'),$until->modify('-7 days'));
            $latest=$this->records->runs(null,self::stamp($until));
            $this->db->commit();
        }catch(Throwable $e){
            if($this->db->inTransaction())$this->db->rollBack();
            throw $e;
        }
        $changes=self::compare($a,$b);
        return $this->header()+['partial_week'=>$until<$end,'selected'=>$a,'previous'=>$b,
            'comparison'=>$changes,'insights'=>self::insights($a,$changes),
            'latest_run'=>$latest?$this->item($latest[0]):null];
    }
}
