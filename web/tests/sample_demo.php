<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
require dirname(__DIR__).'/src/Services/ExperimentalDemo.php';
$passed = 0;
function check(bool $yes, string $name): void { global $passed; if (!$yes) throw new RuntimeException($name); $passed++; echo "PASS $name\n"; }
function rejects(callable $fn): bool { try { $fn(); return false; } catch (Throwable) { return true; } }
check(!ExperimentalDemo::enabled(), 'demo cannot activate outside local development server');
$ok = ['sample_id'=>'sample-1','model_version'=>'five_input_adjustment_v2','status'=>'simulation_only','direction'=>'Increase','action'=>'Increase_duration'];
check(ExperimentalDemo::validateResult(json_encode($ok), 'sample-1')===$ok, 'valid shape accepted');
foreach (['bad JSON'=>'{','wrong sample'=>json_encode([...$ok,'sample_id'=>'other']),
    'incompatible action'=>json_encode([...$ok,'action'=>'Reduce_both']),
    'raw output'=>json_encode([...$ok,'raw_model_direction'=>'Increase']),
    'withheld with advice'=>json_encode([...$ok,'status'=>'policy_withheld']),
    'missing field'=>json_encode(['sample_id'=>'sample-1'])] as $name=>$raw) {
    check(rejects(fn()=>ExperimentalDemo::validateResult($raw,'sample-1')), $name.' rejected');
}
check(rejects(fn()=>ExperimentalDemo::runProcess([PHP_BINARY,'-r','usleep(500000);'],'{}',0.05)), 'process timeout terminates without advice');
check(rejects(fn()=>ExperimentalDemo::runProcess([PHP_BINARY,'-r','exit(1);'],'{}')), 'nonzero process exit rejected');
check(ExperimentalDemo::runProcess([PHP_BINARY,'-r','echo "ok";'],'{}')==='ok', 'process transport works');

$base='http://127.0.0.1:8085'; $c=curl_init(); curl_setopt($c,CURLOPT_COOKIEFILE,'');
function request(string $method, string $path, ?array $body=null, ?string $csrf=null): array {
    global $base,$c;
    curl_setopt_array($c,[CURLOPT_URL=>$base.$path,CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>20,
        CURLOPT_HTTPHEADER=>array_filter(['Content-Type: application/json',$csrf?'X-CSRF-Token: '.$csrf:null]),
        CURLOPT_POSTFIELDS=>$body===null?null:json_encode($body),CURLOPT_CUSTOMREQUEST=>$method]);
    $raw=curl_exec($c); return [curl_getinfo($c,CURLINFO_HTTP_CODE),json_decode((string)$raw,true)];
}
[$status,$catalog]=request('GET','/api/experimental-demo');
check($status===200 && count($catalog['data']['samples'])===8,'fixed catalog available');
$csrf=request('GET','/api/auth/csrf')[1]['data']['csrf_token'];
check(request('POST','/api/experimental-demo',['sample_id'=>'sample-1'])[0]===403,'CSRF required');
foreach ([['sample_id'=>'unknown'],['sample_id'=>'sample-1','workout_id'=>'1'],['sample_id'=>'sample-1','hours_sleep'=>8],['model_path'=>'arbitrary']] as $bad) {
    check(request('POST','/api/experimental-demo',$bad,$csrf)[0]===422,'unknown fixture or extra input rejected');
}
$expected=['Increase_duration','Maintain_both','Reduce_duration','Reduce_intensity','Reduce_both',null,null,null];
foreach($catalog['data']['samples'] as $i=>$sample) {
    [$status,$result]=request('POST','/api/experimental-demo',['sample_id'=>$sample['id']],$csrf);
    check($status===200 && $result['data']['action']===$expected[$i], 'HTTP '.$sample['id'].' expected action');
    if ($expected[$i]===null) check($result['data']['direction']===null, 'withheld HTTP direction is null');
}
check(request('GET','/api/workouts')[0]===401,'demo does not authenticate or expose records');
echo "$passed sample-demo checks passed; no account or database fixture created.\n";
