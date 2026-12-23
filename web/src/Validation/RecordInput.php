<?php
declare(strict_types=1);

final class RecordInput
{
    public static function fail(string $field, string $message): never
    { throw new ApiError(422,'validation_failed','Check the supplied fields.',[$field=>$message]); }

    public static function fields(array $body, array $allowed): void
    {
        foreach(array_keys($body) as $key) if(!in_array($key,$allowed,true)) self::fail($key,'Unexpected or read-only field.');
    }

    public static function revision(array $body): int
    {
        $r=$body['expected_revision']??null;
        if(!is_int($r)||$r<1||$r>4294967294) self::fail('expected_revision','Supply the last saved positive integer revision.');
        return $r;
    }

    public static function uuid(mixed $v): string
    {
        if(!is_string($v)||!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D',$v)) self::fail('client_request_id','Supply a lowercase UUID v4 for this create attempt.');
        return $v;
    }

    public static function values(array $body, bool $workout): array
    {
        $out=[];
        $limits=$workout?['duration_seconds'=>999999999.999,'average_heart_rate_bpm'=>99999.999]:['sleep_hours'=>99999.999];
        foreach($limits as $key=>$max) if(array_key_exists($key,$body)) {
            $v=$body[$key];
            if($v!==null && ((!is_int($v)&&!is_float($v))||!is_finite((float)$v)||$v<0||$v>$max||abs($v*1000-round($v*1000))>0.0001)) self::fail($key,'Use a non-negative number with at most three decimal places within storage capacity, or null.');
            $out[$key]=$v;
        }
        if(array_key_exists('stress_level',$body)) {
            $v=$body['stress_level'];
            if($v!==null&&(!is_int($v)||$v<1||$v>10)) self::fail('stress_level','Choose an integer from 1 to 10, or null to skip.');
            $out['stress_level']=$v;
        }
        if(array_key_exists('exercise_intensity',$body)) {
            $v=$body['exercise_intensity'];
            if($v!==null&&!in_array($v,['Low','Medium','High'],true)) self::fail('exercise_intensity','Choose exactly Low, Medium or High, or null.');
            $out['exercise_intensity']=$v;
        }
        if(array_key_exists('sport_type',$body)) {
            $v=$body['sport_type'];
            if($v!==null&&(!is_string($v)||trim($v)===''||mb_strlen($v)>64||preg_match('/[\x00-\x1F\x7F]/u',$v))) self::fail('sport_type','Use 1–64 characters or null.');
            $out['sport_type']=$v===null?null:trim($v);
        }
        if(array_key_exists('started_at',$body)) {
            $v=$body['started_at'];
            if($v!==null) {
                $format=is_string($v)&&str_contains($v,'.')?'Y-m-d\TH:i:s.uP':'Y-m-d\TH:i:sP';
                $date=is_string($v)?DateTimeImmutable::createFromFormat('!'.$format,$v):false;
                if(!$date||$date->format($format)!==$v||!str_ends_with($v,'+08:00')||$date->format('Y')<'1000') self::fail('started_at','Use YYYY-MM-DDTHH:MM:SS+08:00 (optional six fractional digits) or null.');
                if($date>new DateTimeImmutable()) self::fail('started_at','A completed workout cannot start in the future.');
                $v=$date->format('Y-m-d H:i:s.u');
            }
            $out['started_at']=$v;
        }
        return $out;
    }
}
