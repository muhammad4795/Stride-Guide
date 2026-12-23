<?php
declare(strict_types=1);

// Direct implementation of COMPLETE_HEURISTIC_POLICY_V0_4.md. No model or population cutoffs.
final class HeuristicRulesV04
{
    public const VERSION='experimental-heuristic-v0.4';
    public static function evaluate(float $sleep,int $stress,float $durationSeconds,string $intensity,?float $hr=null): array
    {
        if(!is_finite($sleep)||$sleep<0||$sleep>24||$stress<1||$stress>10||
            !is_finite($durationSeconds)||$durationSeconds<=0||!in_array($intensity,['Low','Medium','High'],true)||
            ($hr!==null&&(!is_finite($hr)||$hr<0)))throw new InvalidArgumentException('Invalid demonstration inputs');
        $s=$sleep<7;$t=$stress>=8;
        if($s&&$t)$rule=$intensity==='Low'?'H1':'H2';
        elseif($s!==$t)$rule=$intensity==='High'?'H4':'H3';
        elseif($intensity==='Low')$rule=$stress<=3?'H5':'H6';
        else $rule='H7';
        [$direction,$duration,$effort,$explanation]=match($rule){
            'H1'=>['Reduce','reduce','unchanged','Both project condition flags apply. Low has no lower category, so this convention shortens the comparison run.'],
            'H2'=>['Reduce','reduce','reduce','Both project condition flags apply; the convention reduces both duration and effort.'],
            'H3'=>['Reduce','reduce','unchanged','One project condition flag applies. This convention changes duration without treating Medium effort itself as excessive.'],
            'H4'=>['Reduce','unchanged','reduce','One project condition flag applies. For a High reference, this convention prioritises lower effort; High is not inherently inappropriate.'],
            'H5'=>['Increase','increase','unchanged','This demonstration assumes a suitable progression context and assigns longer duration to this sleep/stress/Low-effort combination. These inputs cannot establish a need or capacity to progress.'],
            'H6'=>['Maintain','unchanged','unchanged','This stress band uses an explicit hold convention. It does not establish that repeating the run is optimal.'],
            'H7'=>['Maintain','unchanged','unchanged','Medium and High references use an explicit no-progression convention. This is not a finding of recovery or permission for consecutive hard sessions.']
        };
        $action=match(true){
            $duration==='increase'=>'Longer than the selected run, at the same effort category.',
            $duration==='reduce'&&$effort==='reduce'=>'Shorter than the selected run, at a lower effort category.',
            $duration==='reduce'=>'Shorter than the selected run, at the same effort category.',
            $effort==='reduce'=>'Same duration as the selected run, at a lower effort category.',
            default=>'Same duration and effort category as the selected run.'
        };
        return ['policy_version'=>self::VERSION,'status'=>'demonstration_only','input_state'=>'complete',
            'context_state'=>'unverified','readiness_established'=>false,'rule'=>$rule,'direction'=>$direction,
            'affected_dimensions'=>array_keys(array_filter(['duration'=>$duration!=='unchanged','intensity'=>$effort!=='unchanged'])),
            'changes'=>['duration'=>$duration,'intensity'=>$effort],'action'=>$action,'explanation'=>$explanation,
            'comparison'=>['duration_seconds'=>$durationSeconds,'exercise_intensity'=>$intensity],
            'optional_context'=>['average_heart_rate_bpm'=>$hr],
            'flags'=>['sleep_below_7'=>$s,'stress_at_least_8'=>$t],
            'context_limitations'=>[
                'Reference comparability and suitability are not established by these fields.',
                'Illness, injury, return after a break, races and unusual conditions have no specified assessment gates.',
                'Progression history and cumulative load are not assessed; repeated results are not a progression schedule.'
            ],
            'warning'=>'Experimental demonstration, not validated training advice. Complete inputs do not establish readiness to exercise or progress. No amount, target minutes, HR zone or category step is prescribed.'];
    }
}
