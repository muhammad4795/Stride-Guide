<?php
declare(strict_types=1);
// Independent session lifecycle checks; buffer output until sessions are closed.
ob_start();
$config = require dirname(__DIR__) . '/src/bootstrap.php';
if (PHP_SAPI !== 'cli') exit(1);
$passed = 0;
function verifySession(bool $ok, string $label): void { global $passed; if (!$ok) throw new RuntimeException($label); $passed++; echo "PASS $label\n"; }
AppSession::start($config);
$initial = session_id();
AppSession::authenticate('123');
verifySession(session_id() !== $initial, 'authentication changes session ID');
$_SESSION['last_seen'] = time() - 1801;
session_write_close();
AppSession::start($config);
verifySession(!isset($_SESSION['user_id']), 'idle expiry');
AppSession::authenticate('123');
$_SESSION['authenticated_at'] = time() - 28801;
session_write_close();
AppSession::start($config);
verifySession(!isset($_SESSION['user_id']), 'absolute expiry');
verifySession(strlen($_SESSION['csrf_token']) === 64, 'expiry supplies new anonymous token');
session_write_close();
$secure = $config; $secure['SESSION_SECURE'] = 'true';
AppSession::start($secure);
$params = session_get_cookie_params();
verifySession($params['secure'] && $params['httponly'] && $params['samesite'] === 'Lax', 'HTTPS cookie configuration');
verifySession(ini_get('session.use_strict_mode') === '1' && ini_get('session.use_only_cookies') === '1', 'strict cookie-only sessions');
$_SESSION = []; session_destroy();
echo "$passed session checks passed.\n";
ob_end_flush();
