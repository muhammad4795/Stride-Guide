<?php
// Offline fixture export: actual evaluator, fictional references; no database/network.
require_once __DIR__.'/../src/Services/HeuristicRulesV04.php';
$out=[];
foreach (['Low','Medium','High'] as $index=>$effort) {
    foreach ([[8,2],[6,8],[8,5],[6,5]] as [$sleep,$stress]) {
        $r=HeuristicRulesV04::evaluate($sleep,$stress,1680.251,$effort,null);
        $r['reference']=['id'=>(string)($index+1),'revision'=>2,'source'=>'polar','sport_type'=>'RUNNING','started_at'=>'2026-01-01T08:00:00+08:00','duration_seconds'=>1680.251,'exercise_intensity'=>$effort,'average_heart_rate_bpm'=>null,'review_status'=>'confirmed'];
        $r['temporary_condition']=['mode'=>'hypothetical','sleep_hours'=>$sleep,'stress_level'=>$stress,'observed_at'=>'2026-11-13T08:00:00+08:00'];
        $out[($index+1).':'.$sleep.':'.$stress]=$r;
    }
}
echo json_encode($out,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE);
