<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/src/Http/Api.php';
require_once dirname(__DIR__).'/src/Services/RuleTestAssessment.php';
date_default_timezone_set('Asia/Kuala_Lumpur');
$checks=0;
function ok(bool $yes,string $label):void {global $checks;if(!$yes)throw new RuntimeException($label);$checks++;}
function error(callable $fn,string $code):void {try{$fn();}catch(ApiError $e){ok($e->errorCode===$code,'expected '.$code.' got '.$e->errorCode);return;}throw new RuntimeException('Missing error '.$code);}
$matrix=[['H3','H3','H4'],['H3','H3','H4'],['H1','H2','H2'],['H5','H7','H7'],['H6','H7','H7'],['H3','H3','H4']];
$actions=['H1'=>['Reduce',['duration'],'reduce','unchanged'],'H2'=>['Reduce',['duration','intensity'],'reduce','reduce'],'H3'=>['Reduce',['duration'],'reduce','unchanged'],'H4'=>['Reduce',['intensity'],'unchanged','reduce'],'H5'=>['Increase',['duration'],'increase','unchanged'],'H6'=>['Maintain',[],'unchanged','unchanged'],'H7'=>['Maintain',[],'unchanged','unchanged']];
$counts=array_fill_keys(array_keys($actions),0);$cell=0;
foreach([6,8] as $sleep)foreach([2,5,9] as $stress){foreach(['Low','Medium','High'] as $index=>$intensity){
    $r=HeuristicRulesV04::evaluate($sleep,$stress,1680.251,$intensity,null);$rule=$matrix[$cell][$index];$counts[$r['rule']]++;
    ok($r['rule']===$rule,'18-cell rule');ok([$r['direction'],$r['affected_dimensions'],$r['changes']['duration'],$r['changes']['intensity']]===$actions[$rule],'action semantics');
    ok($intensity!=='Low'||$r['changes']['intensity']==='unchanged','Low floor');
    ok($r['status']==='demonstration_only'&&!$r['readiness_established']&&$r['context_state']==='unverified','no readiness claim');
    foreach([0,90,143,157,250,99999] as $hr){$variant=HeuristicRulesV04::evaluate($sleep,$stress,1680.251,$intensity,$hr);unset($variant['optional_context']);$base=$r;unset($base['optional_context']);ok($variant===$base,'HR invariance');}
    foreach([0.001,60,4260,5700,5760,100000] as $duration){$v=HeuristicRulesV04::evaluate($sleep,$stress,$duration,$intensity);ok($v['rule']===$rule&&$v['comparison']['duration_seconds']===$duration*1.0,'duration invariant and exact reference');}
}$cell++;}
ok($counts===['H1'=>1,'H2'=>2,'H3'=>6,'H4'=>3,'H5'=>1,'H6'=>1,'H7'=>4],'branch totals');
foreach([[6.99,3,'H3'],[7,3,'H5'],[7,4,'H6'],[7,7,'H6'],[7,8,'H3'],[0,1,'H3'],[24,10,'H3']] as [$sleep,$stress,$rule])ok(HeuristicRulesV04::evaluate($sleep,$stress,60,'Low')['rule']===$rule,'boundary');
foreach([[NAN,5,60,'Low',null],[INF,5,60,'Low',null],[-1,5,60,'Low',null],[24.01,5,60,'Low',null],[8,0,60,'Low',null],[8,11,60,'Low',null],[8,5,0,'Low',null],[8,5,INF,'Low',null],[8,5,60,'Other',null],[8,5,60,'Low',NAN],[8,5,60,'Low',-1]] as $args){try{HeuristicRulesV04::evaluate(...$args);throw new RuntimeException('Invalid accepted');}catch(InvalidArgumentException){ok(true,'invalid evaluator');}}
$now=new DateTimeImmutable('2026-11-12T19:00:00+08:00');
$r=['id'=>'21','user_id'=>'1','revision'=>4,'source'=>'polar','sport_type'=>'RUNNING','review_status'=>'confirmed','started_at'=>'2026-11-12 18:00:00','duration_seconds'=>'1320.125','exercise_intensity'=>'Medium','average_heart_rate_bpm'=>null];
$session=[];$context=RuleTestAssessment::issue($r,'1',4,$session,$now);
$body=['expected_owner'=>'1','expected_revision'=>4,'sleep_hours'=>8,'stress_level'=>2,'condition_mode'=>'hypothetical','context_confirmed'=>true,'assessment_token'=>$context['assessment_token']];
$evaluate=function(array $b,array $row)use($session,$now){$copy=$session;return RuleTestAssessment::evaluate($b,$row,'1',$copy,$now);};
ok($evaluate($body,$r)['rule']==='H7','optional HR accepted');
foreach(['sleep_hours','stress_level'] as $field){foreach([null,''] as $missing)error(fn()=>$evaluate(array_replace($body,[$field=>$missing]),$r),'missing_information');$b=$body;unset($b[$field]);error(fn()=>$evaluate($b,$r),'missing_information');}
foreach([['sleep_hours','8'],['sleep_hours',true],['stress_level',2.5],['stress_level','2'],['stress_level',0],['sleep_hours',25]] as [$key,$value])error(fn()=>$evaluate(array_replace($body,[$key=>$value]),$r),'invalid_information');
error(fn()=>$evaluate(array_replace($body,['expected_owner'=>'2']),$r),'account_changed');
error(fn()=>$evaluate($body,array_replace($r,['user_id'=>'2'])),'not_found');
error(fn()=>$evaluate(array_replace($body,['expected_revision'=>3]),$r),'stale_record');
foreach([['review_status','pending'],['source','unsupported'],['sport_type','OTHER'],['started_at',null],['started_at','2026-11-13 00:00:00']] as [$key,$value])error(fn()=>$evaluate($body,array_replace($r,[$key=>$value])),'reference_context_limitation');
foreach(['running','RUNNING','TRAIL_RUNNING','TREADMILL_RUNNING'] as $sport){
    $manual=array_replace($r,['source'=>'manual','sport_type'=>$sport]);
    ok($evaluate($body,$manual)===$evaluate($body,$r),'manual and Polar same result for identical inputs');
}
foreach([null,''] as $sport)error(fn()=>$evaluate($body,array_replace($r,['source'=>'manual','sport_type'=>$sport])),'reference_activity_unclassified');
foreach(['Walking','CYCLING','Running','other'] as $sport)error(fn()=>$evaluate($body,array_replace($r,['source'=>'manual','sport_type'=>$sport])),'reference_context_limitation');
foreach([['duration_seconds',null],['duration_seconds',0],['exercise_intensity',null]] as [$key,$value])error(fn()=>$evaluate($body,array_replace($r,[$key=>$value])),'reference_information_missing');
ok($evaluate($body,array_replace($r,['average_heart_rate_bpm'=>-1]))===$evaluate($body,$r),'unusable HR cannot gate assessment');
error(fn()=>$evaluate(array_replace($body,['context_confirmed'=>false]),$r),'demonstration_acknowledgement_required');
error(fn()=>$evaluate(array_replace($body,['assessment_token'=>'wrong']),$r),'assessment_context_expired');
$nextDay=$now->modify('+1 day');error(function()use($body,$r,$session,$nextDay){RuleTestAssessment::evaluate($body,$r,'1',$session,$nextDay);},'assessment_context_expired');
$copy=$session;RuleTestAssessment::evaluate($body,$r,'1',$copy,$now);error(function()use($body,$r,$copy,$now){RuleTestAssessment::evaluate($body,$r,'1',$copy,$now);},'assessment_context_expired');
foreach(['18'=>[1680.251,143],'20'=>[2280.375,157],'21'=>[1320.125,149]] as $id=>[$duration,$hr])foreach([[8,2,'H7'],[8,5,'H7'],[6,5,'H3'],[8,8,'H3'],[6,8,'H2']] as [$sleep,$stress,$rule]){
    $result=HeuristicRulesV04::evaluate($sleep,$stress,$duration,'Medium',$hr);ok($result['rule']===$rule&&$result['comparison']['duration_seconds']===$duration,'Polar example '.$id);
}
echo "$checks v0.4 assertions passed; 18 cells, boundaries, invalid/missing inputs, HR/duration invariance, 15 hypothetical Polar examples and assessment protections. No database writes.\n";
