<?php
// Run with the local development server running. No login or data mutations.
declare(strict_types=1);
function call(string $path,string $method='GET'): array {
 $c=curl_init('http://127.0.0.1:8085'.$path);
 curl_setopt_array($c,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_TIMEOUT=>10]);
 $body=curl_exec($c);$status=curl_getinfo($c,CURLINFO_HTTP_CODE);curl_close($c);return [$status,$body];
}
foreach([['/rule-test','GET',302],['/api/rule-test','GET',401],['/api/rule-test','POST',401],['/rule-test','POST',405],['/assets/js/rule-test.js','GET',200]] as [$p,$m,$expected]) {
 [$actual,$body]=call($p,$m);if($actual!==$expected)throw new RuntimeException("$m $p expected $expected got $actual");
 echo "PASS $m $p $actual\n";
}
