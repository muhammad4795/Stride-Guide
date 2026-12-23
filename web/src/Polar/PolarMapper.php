<?php
declare(strict_types=1);

final class PolarMapper
{
    public const VERSION='polar-running-v2';
    public const RUNNING_TYPES=[
        'RUNNING','JOGGING','ROAD_RUNNING','TRAIL_RUNNING','TREADMILL_RUNNING',
        'TRACK_AND_FIELD_RUNNING','ULTRARUNNING_RUNNING'
    ];
    // Standalone land-running profiles only. Exact provider identifiers, never substring/HR inference.
    public static function runningSport(array $row): ?string
    {
        $sport=$row['detailed_sport_info']??null;
        if($sport===null||$sport==='')$sport=$row['sport']??null;
        return is_string($sport)&&in_array($sport,self::RUNNING_TYPES,true)?$sport:null;
    }
    public static function map(mixed $row,string $polarId): ?array
    {
        if(!is_array($row)||!is_string($row['id']??null)||!preg_match('/^[A-Za-z0-9_-]{1,128}$/D',$row['id']))return null;
        // Token endpoint + registration establishes identity. If exercise identifies an owner,
        // require it to agree; never follow its link as an outbound URL.
        if(isset($row['polar_user']) && (!is_string($row['polar_user'])||!preg_match('#^https://(?:www\.)?polaraccesslink(?:\.com)?/v3/users/([1-9][0-9]*)/?$#D',$row['polar_user'],$m)||$m[1]!==$polarId))return null;
        $sport=$row['sport']??null;
        if(!is_string($sport)||$sport===''||mb_strlen($sport)>64||preg_match('/[\x00-\x1F\x7F]/u',$sport))$sport=null;
        // Preserve provider's declared activity name, including non-running activities.
        $hr=$row['heart_rate']['average']??null;
        if((!is_int($hr)&&!is_float($hr))||!is_finite((float)$hr)||$hr<0||$hr>99999.999||abs($hr*1000-round($hr*1000))>0.0001)$hr=null;
        $duration=self::duration($row['duration']??null);
        $started=self::start($row['start_time']??null,$row['start_time_utc_offset']??null);
        return ['exercise_id'=>$row['id'],'sport_type'=>$sport,'started_at'=>$started,'duration_seconds'=>$duration,'average_heart_rate_bpm'=>$hr];
    }
    public static function duration(mixed $v): ?float
    {
        if(!is_string($v)||!preg_match('/^P(?:(\d+)D)?(?:T(?:(\d+)H)?(?:(\d+)M)?(?:(\d+(?:\.\d{1,3})?)S)?)?$/D',$v,$m)||!preg_match('/\d/',$v))return null;
        $s=(float)($m[1]??0)*86400+(float)($m[2]??0)*3600+(float)($m[3]??0)*60+(float)($m[4]??0);
        return is_finite($s)&&$s<=999999999.999?round($s,3):null;
    }
    public static function start(mixed $v,mixed $offset): ?string
    {
        if(!is_string($v)||!preg_match('/^(\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2})(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})?$/D',$v,$m))return null;
        $zone=$m[3]??'';
        if($zone==='') {
            if(!is_int($offset)||$offset < -840 ||$offset>840)return null;
            $zone=sprintf('%s%02d:%02d',$offset<0?'-':'+',intdiv(abs($offset),60),abs($offset)%60);
        } elseif($zone==='Z') $zone='+00:00';
        if(!preg_match('/^[+-](\d{2}):(\d{2})$/D',$zone,$z)||(int)$z[1]>14||(int)$z[2]>59||((int)$z[1]===14&&(int)$z[2]!==0))return null;
        $micros=str_pad(ltrim($m[2]??'', '.'),6,'0');
        $input=$m[1].'.'.$micros.$zone;
        $d=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s.uP',$input);
        if(!$d||$d->format('Y-m-d\TH:i:s.uP')!==$input||$d->format('Y')<'1000')return null;
        if(is_int($offset) && ($m[3]??'')!=='' && $d->getOffset()!==$offset*60)return null;
        return $d->setTimezone(new DateTimeZone('Asia/Kuala_Lumpur'))->format('Y-m-d H:i:s.u');
    }
}
