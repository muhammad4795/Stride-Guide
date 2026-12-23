<?php
declare(strict_types=1);
// No access/error streams: callback URLs contain authorization codes.
// Run with XAMPP PHP; Ctrl+C stops this foreground launcher and its child.
if(PHP_SAPI!=='cli')exit(1);
chdir(dirname(__DIR__));
$null=PHP_OS_FAMILY==='Windows'?'NUL':'/dev/null';
$env=getenv();$env['STRIDE_PRIVATE_HTTP_LOGS']='1';
$command=[PHP_BINARY,'-d','display_errors=0','-d','log_errors=0','-S','127.0.0.1:8085','-t','web/public','web/public/router.php'];
$process=proc_open($command,[0=>['file',$null,'r'],1=>['file',$null,'w'],2=>['file',$null,'w']],$pipes,null,$env,['bypass_shell'=>true]);
if(!is_resource($process))throw new RuntimeException('Private server could not start.');
register_shutdown_function(static function()use($process){if(is_resource($process)){proc_terminate($process);proc_close($process);}});
echo "Private local server requested at http://127.0.0.1:8085. Request/error logging suppressed.\n";
echo "Stop any existing 8085 server first; check /api/auth/csrf. Ctrl+C stops this server.\n";
$code=proc_close($process);exit($code<0?1:$code);
