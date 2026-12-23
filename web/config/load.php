<?php
declare(strict_types=1);

// A deliberately small KEY=value loader. No interpolation, eval or shell parsing.
function loadConfig(string $path): array
{
    if (!is_file($path)) {
        throw new RuntimeException('Local configuration is missing.');
    }
    $config = [];
    foreach (file($path, FILE_IGNORE_NEW_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) continue;
        if (!preg_match('/^([A-Z_]+)=(.*)$/D', $line, $parts)) {
            throw new RuntimeException('Invalid configuration line.');
        }
        $config[$parts[1]] = $parts[2];
    }
    foreach (['APP_ORIGIN', 'DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER', 'DB_PASSWORD', 'SESSION_SECURE'] as $key) {
        if (!array_key_exists($key, $config)) throw new RuntimeException('Missing configuration key.');
    }
    if (!preg_match('/^[a-zA-Z0-9_]+$/D', $config['DB_NAME']) ||
        !preg_match('/^[a-zA-Z0-9.:-]+$/D', $config['DB_HOST']) ||
        !ctype_digit($config['DB_PORT']) || (int)$config['DB_PORT'] < 1 || (int)$config['DB_PORT'] > 65535 ||
        !in_array($config['SESSION_SECURE'], ['true', 'false'], true)) {
        throw new RuntimeException('Invalid database or cookie configuration.');
    }
    $origin = parse_url($config['APP_ORIGIN']);
    if (!$origin || !isset($origin['scheme'], $origin['host']) ||
        isset($origin['path']) || isset($origin['query']) || isset($origin['user']) || isset($origin['fragment']) ||
        !in_array($origin['scheme'], ['http', 'https'], true)) {
        throw new RuntimeException('APP_ORIGIN must be an origin without a path.');
    }
    if ($origin['scheme'] === 'http' && !in_array($origin['host'], ['127.0.0.1', 'localhost', '[::1]'], true)) {
        throw new RuntimeException('HTTP is permitted only on loopback.');
    }
    if ($origin['scheme'] === 'https' && $config['SESSION_SECURE'] !== 'true') {
        throw new RuntimeException('HTTPS requires Secure cookies.');
    }
    return $config;
}
