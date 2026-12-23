<?php
declare(strict_types=1);
$config = require dirname(__DIR__) . '/src/bootstrap.php';
if (PHP_SAPI !== 'cli' || $config['DB_NAME'] !== 'fyp2_adaptive_dev' || $config['APP_ORIGIN'] !== 'http://127.0.0.1:8085') exit(1);
$db = Database::connect($config);
$base = $config['APP_ORIGIN'];
$passed = 0;
function ok(bool $condition, string $label): void { global $passed; if (!$condition) throw new RuntimeException($label); echo "PASS $label\n"; $passed++; }
function client(): CurlHandle { $c = curl_init(); curl_setopt($c, CURLOPT_COOKIEFILE, ''); return $c; }
function callApi(CurlHandle $c, string $method, string $path, mixed $body = null, ?string $csrf = null, array $extra = []): array {
    global $base;
    $headers = ['Content-Type: application/json'];
    foreach ($extra as $header) if (str_starts_with(strtolower($header), 'content-type:')) $headers = [];
    if ($csrf !== null) $headers[] = 'X-CSRF-Token: ' . $csrf;
    $responseHeaders = [];
    curl_setopt_array($c, [CURLOPT_URL => $base . $path, CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 10, CURLOPT_HTTPHEADER => array_merge($headers, $extra),
        CURLOPT_HEADERFUNCTION => static function ($c, $line) use (&$responseHeaders) { $responseHeaders[] = trim($line); return strlen($line); }]);
    curl_setopt($c, CURLOPT_POSTFIELDS, $body === null ? null : (is_string($body) ? $body : json_encode($body, JSON_THROW_ON_ERROR)));
    curl_setopt($c, CURLOPT_CUSTOMREQUEST, $method);
    $raw = curl_exec($c);
    if ($raw === false) throw new RuntimeException(curl_error($c));
    return ['status' => curl_getinfo($c, CURLINFO_HTTP_CODE), 'json' => json_decode($raw, true), 'headers' => implode("\n", $responseHeaders), 'raw' => $raw];
}
function token(CurlHandle $c): string { return callApi($c,'GET','/api/auth/csrf')['json']['data']['csrf_token']; }
function cookie(CurlHandle $c): string {
    foreach (curl_getinfo($c, CURLINFO_COOKIELIST) as $line) { $parts = explode("\t", $line); if (($parts[5] ?? '') === 'fyp2_session') return $parts[6]; }
    throw new RuntimeException('No session cookie');
}
$c = client(); $outsider = client();
$email = 'auth-' . bin2hex(random_bytes(8)) . '@example.test';
$password = 'Test-only-Password-42!';
try {
    ok(callApi($c,'GET','/api/auth/me')['status'] === 401, 'anonymous me');
    $r = callApi($c,'GET','/api/auth/csrf'); $csrf = $r['json']['data']['csrf_token'];
    ok(strlen($csrf) === 64, 'CSRF bootstrap');
    // First response set the cookie; a fresh client verifies flags.
    $r = callApi($outsider,'GET','/api/auth/csrf');
    ok(str_contains(strtolower($r['headers']),'httponly') && str_contains(strtolower($r['headers']),'samesite=lax'), 'HttpOnly and SameSite cookies');
    ok(str_contains(strtolower($r['headers']),'cache-control: no-store'), 'no-store responses');
    ok(callApi($c,'POST','/api/auth/register',new stdClass())['status'] === 403, 'registration requires CSRF');
    ok(callApi($c,'POST','/api/auth/login',new stdClass(),'wrong')['status'] === 403, 'login requires correct CSRF');
    ok(callApi($c,'POST','/api/auth/logout',new stdClass(),$csrf,['Origin: https://untrusted.example'])['status'] === 403, 'cross-origin blocked');
    ok(callApi($c,'POST','/api/auth/register','{',$csrf)['status'] === 400, 'malformed JSON');
    ok(callApi($c,'POST','/api/auth/register','[]',$csrf)['status'] === 400, 'array body rejected');
    ok(callApi($c,'POST','/api/auth/register',str_repeat('x',8193),$csrf)['status'] === 413, 'oversized body');
    ok(callApi($c,'POST','/api/auth/register','{}',$csrf,['Content-Type: text/plain'])['status'] === 415, 'content type enforced');
    $input = ['email' => $email, 'password' => $password, 'display_name' => 'Test Runner', 'timezone' => 'Asia/Kuala_Lumpur'];
    ok(callApi($c,'POST','/api/auth/register',array_merge($input,['timezone'=>'invalid']),$csrf)['status'] === 422, 'timezone validation');
    ok(callApi($c,'POST','/api/auth/register',array_merge($input,['password'=>'short']),$csrf)['status'] === 422, 'password minimum');
    ok(callApi($c,'POST','/api/auth/register',array_merge($input,['password'=>str_repeat('a',73)]),$csrf)['status'] === 422, 'bcrypt byte limit');
    ok(callApi($c,'POST','/api/auth/register',array_merge($input,['user_id'=>'1']),$csrf)['status'] === 422, 'owner injection rejected');
    $oldId = cookie($c); $input['email'] = strtoupper($email);
    unset($input['timezone']);
    $r = callApi($c,'POST','/api/auth/register',$input,$csrf);
    ok($r['status'] === 201, 'registration');
    ok($r['json']['data']['user']['timezone'] === 'Asia/Kuala_Lumpur', 'Malaysia default on registration');
    ok($r['json']['data']['user']['email'] === $email && is_string($r['json']['data']['user']['id']), 'normalized email and string ID');
    ok(!str_contains($r['raw'],'password_hash') && !str_contains($r['raw'],$password), 'no password leakage');
    $newToken = $r['json']['data']['csrf_token'];
    ok(cookie($c) !== $oldId && $newToken !== $csrf, 'registration rotates session and token');
    $q = $db->prepare('SELECT * FROM users WHERE email=?'); $q->execute([$email]); $row = $q->fetch();
    ok($row && password_verify($password,$row['password_hash']) && $row['password_hash'] !== $password, 'stored password hash');
    ok(callApi($c,'GET','/api/auth/me')['status'] === 200, 'authenticated me');
    ok(callApi($outsider,'GET','/api/auth/me')['status'] === 401, 'session isolation');
    ok(callApi($c,'POST','/api/auth/logout',new stdClass(),$csrf)['status'] === 403, 'old CSRF invalidated');
    $authId = cookie($c);
    $r = callApi($c,'POST','/api/auth/logout',new stdClass(),$newToken); $csrf = $r['json']['data']['csrf_token'];
    ok($r['status'] === 200 && cookie($c) !== $authId, 'logout rotates to anonymous session');
    ok(callApi($c,'GET','/api/auth/me')['status'] === 401, 'logout removes authentication');
    $replay = client(); curl_setopt($replay, CURLOPT_COOKIE, 'fyp2_session=' . $authId);
    ok(callApi($replay,'GET','/api/auth/me')['status'] === 401, 'old authenticated cookie unusable');
    ok(callApi($c,'POST','/api/auth/register',$input,$csrf)['status'] === 409, 'case-normalized duplicate email');
    $bad = callApi($c,'POST','/api/auth/login',['email'=>$email,'password'=>'incorrect'],$csrf);
    $unknown = callApi($c,'POST','/api/auth/login',['email'=>'missing-'.$email,'password'=>'incorrect'],$csrf);
    ok($bad['status'] === 401 && $bad['json'] === $unknown['json'], 'generic invalid-credentials errors');
    $r = callApi($c,'POST','/api/auth/login',['email'=>$email,'password'=>$password],$csrf);
    ok($r['status'] === 200, 'valid login'); $csrf = $r['json']['data']['csrf_token'];
    $q = $db->prepare("UPDATE users SET account_status='disabled' WHERE email=?"); $q->execute([$email]);
    ok(callApi($c,'GET','/api/auth/me')['status'] === 401, 'disabled account loses session access');
    $csrf = token($c);
    ok(callApi($c,'POST','/api/auth/login',['email'=>$email,'password'=>$password],$csrf)['status'] === 401, 'disabled account cannot login');
    ok(callApi($c,'GET','/api/auth/logout')['status'] === 405, 'GET cannot log out');
    ok(callApi($c,'GET','/.env')['status'] === 404, 'environment not public');
    ok(callApi($c,'GET','/src/Database.php')['status'] === 404, 'private source not public');
    ok(callApi($c,'GET','/api/auth/csrf',null,null,['Host: evil.example'])['status'] === 400, 'unapproved host blocked');
    // Independent, unique synthetic limiter key: tests cannot exhaust the user's IP bucket.
    $_SERVER['REMOTE_ADDR'] = 'test-' . bin2hex(random_bytes(12)); $op = 'test';
    $rateFile = dirname(__DIR__) . '/storage/rate-limits/' . hash('sha256',$op.'|'.$_SERVER['REMOTE_ADDR']) . '.json';
    try {
        for ($i=0;$i<30;$i++) RateLimiter::check($op);
        try { RateLimiter::check($op); throw new RuntimeException('Limiter did not reject'); }
        catch (ApiError $e) { ok($e->status === 429, 'rate limit after 30 attempts'); }
    } finally { if (is_file($rateFile)) unlink($rateFile); }
} finally {
    $q = $db->prepare('DELETE FROM users WHERE email=?'); $q->execute([$email]);
    curl_close($c); curl_close($outsider);
}
echo "$passed authentication checks passed; test user removed.\n";
