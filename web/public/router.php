<?php
declare(strict_types=1);
// PHP development server router: never serve arbitrary repository/private files.
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/polar-setup') {
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    header('Referrer-Policy: same-origin');
    header("Content-Security-Policy: default-src 'none'; script-src 'self'; connect-src 'self'; base-uri 'none'; frame-ancestors 'none'");
    readfile(__DIR__ . '/polar-setup.html');
    exit;
}
if ($path === '/') {
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    readfile(__DIR__ . '/index.html');
    exit;
}
if ($path === '/index.html' && is_file(__DIR__ . '/index.html')) return false;
if (is_string($path) && preg_match('#^/assets/[a-zA-Z0-9_./-]+\.(css|js|png|jpg|jpeg|svg|webp|ico)$#D', $path)) {
    $file = realpath(__DIR__ . $path);
    $assets = realpath(__DIR__ . '/assets');
    if ($file && $assets && str_starts_with($file, $assets . DIRECTORY_SEPARATOR) && is_file($file)) return false;
}
require __DIR__ . '/index.php';
