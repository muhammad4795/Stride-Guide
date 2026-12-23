<?php
declare(strict_types=1);

final class AppSession
{
    public static function start(array $config): void
    {
        $path = dirname(__DIR__, 2) . '/storage/sessions';
        if (!is_dir($path) && !mkdir($path, 0700, true) && !is_dir($path)) throw new RuntimeException('Session storage unavailable.');
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        ini_set('session.gc_maxlifetime', '28800');
        session_save_path($path);
        session_name('fyp2_session');
        session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $config['SESSION_SECURE'] === 'true',
            'httponly' => true, 'samesite' => 'Lax']);
        if (!session_start()) throw new RuntimeException('Session unavailable.');
        $now = time();
        if (isset($_SESSION['user_id']) && ($now - ($_SESSION['last_seen'] ?? 0) > 1800 || $now - ($_SESSION['authenticated_at'] ?? 0) > 28800)) {
            self::reset();
        }
        if (isset($_SESSION['user_id'])) $_SESSION['last_seen'] = $now;
        $_SESSION['csrf_token'] ??= bin2hex(random_bytes(32));
    }

    public static function checkCsrf(array $config): void
    {
        $origin = $_SERVER['HTTP_ORIGIN'] ?? null;
        if (($origin !== null && $origin !== $config['APP_ORIGIN']) || ($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '') === 'cross-site') {
            throw new ApiError(403, 'csrf_failed', 'Request origin is not allowed.');
        }
        $token = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
        if (!is_string($token) || !hash_equals($_SESSION['csrf_token'], $token)) {
            throw new ApiError(403, 'csrf_failed', 'Fetch a current CSRF token and retry.');
        }
    }

    public static function reset(): void
    {
        $_SESSION = [];
        if (!session_regenerate_id(true)) throw new RuntimeException('Session rotation failed.');
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    public static function authenticate(string $id): void
    {
        self::reset();
        $_SESSION['user_id'] = $id;
        $_SESSION['authenticated_at'] = $_SESSION['last_seen'] = time();
    }
}
