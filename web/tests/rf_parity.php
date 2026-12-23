<?php
declare(strict_types=1);
require dirname(__DIR__).'/src/bootstrap.php';
require_once dirname(__DIR__).'/src/Services/Direction.php';
$n=0;
$adapter=new Direction(true,function($p)use(&$n){$n++;return Direction::request($p);},null,false);
$dir=dirname(__DIR__,2).'/ml/results/h1_h7_flags_v1/';
$hashes=json_decode(file_get_contents($dir.'output_hashes.json'),true);
foreach(['all_18_states'=>18,'previous_boundary_predictions'=>810,'extended_boundary_predictions'=>2700] as $suite=>$expected){
    $file=$suite.'.csv';
    if(hash_file('sha256',$dir.$file)!==$hashes[$file])throw new Exception('Fixture changed');
    $f=fopen($dir.$file,'r');$keys=fgetcsv($f);$times=[];$branches=[];
    while($line=fgetcsv($f)){
        $r=array_combine($keys,$line);$s=(float)$r['hours_sleep'];$t=(int)$r['stress_level'];
        $p=HeuristicRulesV04::evaluate($s,$t,60*(float)$r['duration_minutes'],$r['intensity'],$n%2?null:(float)$r['avg_heart_rate']);
        $p['temporary_condition']=['sleep_hours'=>$s,'stress_level'=>$t];
        $start=hrtime(true);$out=$adapter->apply($p);$times[]=(hrtime(true)-$start)/1e6;
        $dims=match($r['rule']){'H1','H3','H5'=>['duration'],'H2'=>['duration','intensity'],'H4'=>['intensity'],default=>[]};
        if($out['decision']['source']!=='rf_flags'||$out['direction']!==$r['target']||$out['rule']!==$r['rule']||
            $out['affected_dimensions']!==$dims||isset($r['duration_change'])&&$out['changes']!==['duration'=>$r['duration_change'],'intensity'=>$r['intensity_change']])
            throw new Exception("Parity failure $suite $n");
        $branches[$out['rule']]=true;
    }
    sort($times);if(count($times)!==$expected)throw new Exception('Row count');
    printf("%s %d matched, median %.2f p95 %.2f max %.2f ms\n",$suite,$expected,$times[intdiv($expected,2)],$times[(int)ceil(.95*$expected)-1],max($times));
}
if($n!==3528)throw new Exception('Count');
echo "$n authenticated PHP calls, no fallback\n";
