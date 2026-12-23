<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/Services/CandidateRules.php';
$cases=[
 [6,8,60,'Medium',135,'C1','A4','Reduce'],
 [6,5,100,'High',150,'C2','A1','Reduce'],
 [6,5,60,'High',150,'C2','A2','Reduce'],
 [8,5,80,'Medium',135,'C4',null,'Maintain'],
 [8,2,60,'Low',115,'C3',null,null],
 [6,8,100,'Low',130,'C1','A0',null],
 [8,5,60,'High',150,'C5',null,null],
 [7,8,95,'Medium',142,'C5',null,null],
 [6,5,96,'Medium',142,'C2','A3','Reduce'],
 [7,7,95,'Medium',142,'C4',null,'Maintain'],
 [8,8,50,'Low',130,'C2','A0',null],
 [6,5,40,'Low',110,'C5',null,null]
];
foreach($cases as $c){$r=CandidateRules::evaluate(...array_slice($c,0,5));
 if([$r['rule'],$r['detail_rule'],$r['direction']]!==array_slice($c,5))throw new RuntimeException('Rule mismatch');
 if($r['direction']===null&&$r['action']!==null)throw new RuntimeException('Withheld action leaked');}
foreach([[NAN,5,40,'Low',110],[8,0,40,'Low',110],[8,5,0,'Low',110],[8,5,40,'Other',110],[8,5,40,'Low',INF]] as $bad){
 try{CandidateRules::evaluate(...$bad);throw new RuntimeException('Invalid accepted');}catch(InvalidArgumentException){}}
echo "17 rule/boundary/invalid-input cases passed. No database or provider access.\n";
