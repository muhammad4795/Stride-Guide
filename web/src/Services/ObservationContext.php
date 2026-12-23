<?php
declare(strict_types=1);

final class ObservationContext
{
    public static function issue(string $user, string $id, int $revision): array
    {
        $now=new DateTimeImmutable();
        $token=bin2hex(random_bytes(24));
        $contexts=$_SESSION['stress_contexts']??[];
        $contexts=array_filter($contexts,fn($c)=>substr($c['cutoff'],0,10)===$now->format('Y-m-d'));
        if(count($contexts)>=20) array_shift($contexts);
        $contexts[$token]=['user'=>$user,'id'=>$id,'revision'=>$revision,'cutoff'=>$now->format('Y-m-d H:i:s')];
        $_SESSION['stress_contexts']=$contexts;
        return ['observation_token'=>$token,'stress_observed_at'=>$now->format('Y-m-d\TH:i:sP'),
            'recall_start'=>$now->format('Y-m-d').'T00:00:00+08:00','stress_method_version'=>'SG-stress-today-so-far-v0.1'];
    }

    public static function validate(mixed $token, string $user, string $id, int $revision, ?DateTimeImmutable $now=null): string
    {
        $c=is_string($token)?($_SESSION['stress_contexts'][$token]??null):null;
        $now??=new DateTimeImmutable();
        if(!$c||$c['user']!==$user||$c['id']!==$id||$c['revision']!==$revision||substr($c['cutoff'],0,10)!==$now->format('Y-m-d')) {
            throw new ApiError(409,'observation_context_expired','Refresh the Malaysia-time cutoff and deliberately select stress again.',['stress_level'=>'Reconfirm the answer for the displayed period.']);
        }
        return $c['cutoff'];
    }
}
