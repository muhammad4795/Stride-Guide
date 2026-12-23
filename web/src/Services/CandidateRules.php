<?php
declare(strict_types=1);

// Frozen diagnostic adaptation of discussion draft 0.1. No clinical thresholds.
final class CandidateRules
{
    public const VERSION = 'real-record-rule-test-v0.1';
    public static function evaluate(float $sleep, int $stress, float $minutes, string $intensity, float $hr): array
    {
        if (!is_finite($sleep) || $sleep<0 || $sleep>24 || $stress<1 || $stress>10 ||
            !is_finite($minutes) || $minutes<=0 || !is_finite($hr) || $hr<=0 ||
            !in_array($intensity,['Low','Medium','High'],true)) throw new InvalidArgumentException('Invalid inputs');
        $du = $intensity==='Low'?96:95;
        $hu = ['Low'=>123,'Medium'=>142,'High'=>162][$intensity];
        $s=$sleep<7; $t=$stress>=8; $d=$minutes>$du; $k=$intensity==='High'; $h=$hr>$hu;
        $clear=!($s||$t||$d||$k||$h);
        $rule=$s&&$t?'C1':(($s||$t)&&($d||$k||$h)?'C2':
            ($clear&&$intensity==='Low'&&$stress<=3&&$minutes<=71?'C3':($clear?'C4':'C5')));
        $detail=null; $direction=null; $action=null; $status='policy_withheld';
        $reason='Complete inputs, but this combination has no defined direction in the candidate policy.';
        if ($rule==='C3') {
            $status='progression_unresolved';
            $reason='C3 matches the candidate Increase branch. No Increase recommendation is returned: progression eligibility is not established by these inputs.';
        } elseif ($rule==='C4') {
            $direction='Maintain'; $action='Keep duration and intensity unchanged relative to the selected run.';
            $reason='No candidate flags triggered; C4 uses an assumed suitable reference, not a finding of full recovery.';
        } elseif (in_array($rule,['C1','C2'],true)) {
            $detail=$intensity==='Low'&&$h?'A0':($d&&($k||$h)?'A1':(!$d&&($k||$h)?'A2':($d&&!$k&&!$h?'A3':($rule==='C1'&&!$d&&!$k&&!$h?'A4':'A5'))));
            $reason=$rule==='C1'?'Short sleep and high stress match C1.':'A sleep/stress flag and a reference-run flag match C2.';
            $action=match($detail) {
                'A1'=>'Reduce duration and intensity relative to the selected run.',
                'A2'=>'Reduce intensity; keep duration unchanged relative to the selected run.',
                'A3','A4'=>'Reduce duration; keep intensity unchanged relative to the selected run.',
                default=>null
            };
            if($action!==null) $direction='Reduce';
            else $reason.=' No adjustment is defined for this combination ('.$detail.'); the candidate Reduce direction is withheld.';
        }
        if($direction!==null) $status='experimental_only';
        return ['policy_version'=>self::VERSION,'status'=>$status,'direction'=>$direction,'action'=>$action,
            'rule'=>$rule,'detail_rule'=>$detail,'explanation'=>$reason,
            'flags'=>['S_sleep_below_7'=>$s,'T_stress_at_least_8'=>$t,'D_duration_above_reference'=>$d,'K_high_intensity'=>$k,'H_hr_above_reference'=>$h],
            'population_references'=>['duration_minutes'=>$du,'heart_rate_bpm'=>$hu],
            'warning'=>'Experimental rule test—not validated training advice. HR/duration cutoffs describe synthetic training data, not personal physiological limits. No exact dose or date is prescribed.'];
    }
}
