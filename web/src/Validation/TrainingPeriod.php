<?php
declare(strict_types=1);
final class TrainingPeriod
{
    public static function start(array $query,bool $month,DateTimeImmutable $now):DateTimeImmutable
    {
        $key=$month?'month':'date';
        RecordInput::fields($query,[$key]);
        $fmt=$month?'Y-m':'Y-m-d';
        $v=$query[$key]??$now->format($fmt);
        $d=is_string($v)&&!str_contains($v,"\0")?DateTimeImmutable::createFromFormat('!'.$fmt,$v,$now->getTimezone()):false;
        if(!$d||$d->format($fmt)!==$v||$v<'1001-01'||$v>'9998-12-31')
            RecordInput::fail($key,$month?'Use a valid YYYY-MM month.':'Use a valid YYYY-MM-DD date.');
        if($month)return $d;
        $start=$d->modify('monday this week');
        if($start>$now)RecordInput::fail('date','Choose the current week or an earlier week.');
        return $start;
    }
}
