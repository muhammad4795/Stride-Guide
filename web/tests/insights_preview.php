<?php
// CLI only. Produce an isolated UI fixture from the real adapter, without database writes.
if (PHP_SAPI !== 'cli') exit;
require_once dirname(__DIR__).'/src/Services/Direction.php';
$examples=json_decode(file_get_contents(dirname(__DIR__,2).'/docs/OPTION2_BACKEND_EXAMPLES.json'),true,512,JSON_THROW_ON_ERROR);
$rows=[];
foreach (['replay','success'] as $key) {
    $run=$examples[$key]['data']['reference'];
    foreach ([[6.99,5,'rf','Reduce'],[7,5,'rf','Maintain'],[7,8,'fallback','Reduce'],[8,5,'direct','Maintain']] as [$sleep,$stress,$mode,$expected]) {
        $policy=HeuristicRulesV04::evaluate($sleep,$stress,$run['duration_seconds'],$run['exercise_intensity'],$run['average_heart_rate_bpm']);
        $policy['temporary_condition']=['sleep_hours'=>$sleep,'stress_level'=>$stress,'mode'=>'current','observed_at'=>date('c'),'evaluated_at'=>date('c')];
        $adapter=new Direction($mode!=='direct',$mode==='fallback'?static function(){throw new RuntimeException('timeout');}:null,__DIR__.'/insights-test.lock',$mode==='fallback');
        $start=hrtime(true);
        $result=$adapter->apply($policy);
        $ms=(hrtime(true)-$start)/1e6;
        $source=$result['decision']['source'];
        if($source!==['rf'=>'rf_flags','direct'=>'rules_direct','fallback'=>'rules_fallback'][$mode]||$result['direction']!==$expected)throw new RuntimeException('Unexpected decision');
        $result['reference']=$run;
        $result['persistence']=['state'=>'saved','saved'=>true,'history_id'=>'77','replayed'=>false];
        $rows[$run['id'].':'.$sleep.':'.$stress]=$result;
        printf("%s %.2f %d %s %s %s %s %.2f ms\n",$run['source'],$sleep,$stress,$source,$result['direction'],$result['rule'],json_encode($result['changes']),$ms);
    }
}
file_put_contents(__DIR__.'/insights_fixture.json',json_encode(['rows'=>$rows,'examples'=>$examples],JSON_THROW_ON_ERROR));
