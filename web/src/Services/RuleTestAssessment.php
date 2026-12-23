<?php
declare(strict_types=1);
require_once __DIR__.'/HeuristicRulesV04.php';
require_once dirname(__DIR__).'/Polar/PolarMapper.php';

final class RuleTestAssessment
{
    public static function reference(array $r,string $owner,mixed $revision,DateTimeImmutable $now): void
    {
        if((string)$r['user_id']!==$owner)throw new ApiError(404,'not_found','Record not found.');
        if(!is_int($revision)||$revision!==(int)$r['revision'])throw new ApiError(409,'stale_record','Workout changed. Reload runs and prepare a new assessment.');
        if($r['source']==='manual'&&($r['sport_type']===null||trim((string)$r['sport_type'])===''))
            throw new ApiError(422,'reference_activity_unclassified','This manual record has no activity type. Review whether it was a run, save its activity type and reconfirm it before using it.',['sport_type'=>'Running must be explicitly recorded; older unspecified entries are not automatically classified.']);
        // New manual forms use the canonical value "running". Preserve compatibility with
        // explicitly stored Polar-style running profile names; never infer from missing type.
        $running=PolarMapper::runningSport(['sport'=>$r['sport_type']])!==null||($r['source']==='manual'&&$r['sport_type']==='running');
        if(!in_array($r['source'],['polar','manual'],true)||!$running||$r['review_status']!=='confirmed'||
            !$r['started_at']||$r['started_at']>$now->format('Y-m-d H:i:s.u'))
            throw new ApiError(422,'reference_context_limitation','Select a confirmed completed Polar or explicitly classified manual running record with a known past start. This is a reference limitation, not a missing condition answer.');
        $fields=[];
        if($r['duration_seconds']===null||!is_numeric($r['duration_seconds'])||!is_finite((float)$r['duration_seconds'])||(float)$r['duration_seconds']<=0)$fields['duration_seconds']='The selected run needs a positive finite duration.';
        if(!in_array($r['exercise_intensity'],['Low','Medium','High'],true))$fields['exercise_intensity']='The selected run needs a saved manual Low, Medium or High rating.';
        if($fields)throw new ApiError(422,'reference_information_missing','Review the selected run on the main website. Do not guess missing measurements.',$fields);
    }
    public static function issue(array $r,string $owner,int $revision,array &$session,DateTimeImmutable $now): array
    {
        self::reference($r,$owner,$revision,$now);
        $token=bin2hex(random_bytes(24));
        $session['rule_test_assessment']=['token'=>$token,'owner'=>$owner,'id'=>(string)$r['id'],'revision'=>$revision,'cutoff'=>$now->format('c')];
        return ['assessment_token'=>$token,'observed_at'=>$now->format('c'),'timezone'=>'Asia/Kuala_Lumpur'];
    }
    public static function evaluate(array $b,array $r,string $owner,array &$session,DateTimeImmutable $now): array
    {
        if(($b['expected_owner']??null)!==$owner)throw new ApiError(409,'account_changed','Account changed. Reload this page.');
        self::reference($r,$owner,$b['expected_revision']??null,$now);
        $missing=[];$invalid=[];
        foreach(['sleep_hours','stress_level'] as $key)if(!array_key_exists($key,$b)||$b[$key]===null||$b[$key]==='')$missing[$key]='Enter this condition or leave the demonstration unevaluated.';
        $sleep=$b['sleep_hours']??null;$stress=$b['stress_level']??null;
        if(!isset($missing['sleep_hours'])&&((!is_int($sleep)&&!is_float($sleep))||!is_finite((float)$sleep)||$sleep<0||$sleep>24))$invalid['sleep_hours']='Use a finite number from 0 to 24.';
        if(!isset($missing['stress_level'])&&(!is_int($stress)||$stress<1||$stress>10))$invalid['stress_level']='Use an integer from 1 to 10.';
        if($invalid)throw new ApiError(422,'invalid_information','Some condition values are invalid.',$invalid+$missing);
        if($missing)throw new ApiError(422,'missing_information','Condition information is missing. No rule was evaluated.',$missing);
        if(!in_array($b['condition_mode']??null,['current','hypothetical'],true))throw new ApiError(422,'invalid_information','Identify whether these are current or hypothetical conditions.',['condition_mode'=>'Choose current or hypothetical.']);
        if(($b['context_confirmed']??false)!==true)throw new ApiError(422,'demonstration_acknowledgement_required','Acknowledge the hypothetical comparison and unresolved suitability; this is not an eligibility check.');
        $c=$session['rule_test_assessment']??null;$token=$b['assessment_token']??null;
        if(!$c||!is_string($token)||!hash_equals($c['token'],$token)||$c['owner']!==$owner||$c['id']!==(string)$r['id']||$c['revision']!==(int)$r['revision']||
            substr($c['cutoff'],0,10)!==$now->format('Y-m-d')||new DateTimeImmutable($c['cutoff'])>$now)
            throw new ApiError(409,'assessment_context_expired','Prepare a fresh Malaysia-time assessment cutoff and reconfirm the demonstration.');
        unset($session['rule_test_assessment']);
        $hr=$r['average_heart_rate_bpm'];
        $out=HeuristicRulesV04::evaluate((float)$sleep,$stress,(float)$r['duration_seconds'],$r['exercise_intensity'],
            is_numeric($hr)&&is_finite((float)$hr)&&$hr>0?(float)$hr:null);
        $out['temporary_condition']=['mode'=>$b['condition_mode'],'sleep_hours'=>$sleep,'stress_level'=>$stress,'observed_at'=>$c['cutoff'],'evaluated_at'=>$now->format('c'),
            'sleep_period'=>'Most recent main sleep ending before the displayed cutoff','stress_period'=>'Today since waking, so far at the displayed Malaysia-time cutoff'];
        return $out;
    }
}
