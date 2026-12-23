<?php
declare(strict_types=1);

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (is_string($path) && preg_match('~^/api\.php/([a-z_]+)$~D', $path, $m)) {
    $_SERVER['PATH_INFO'] = '/' . $m[1];
    require __DIR__ . '/api.php';
    return;
}
if (in_array($path, ['/api.php','/mcp.php','/openapi.php'], true)) {
    require __DIR__ . $path;
    return;
}
if (in_array($path, ['/assets/app.css','/assets/marketing.css','/assets/multicash.svg','/assets/multicash-small.webp','/assets/multicash-symbol-reverse.svg','/assets/multicash-logo.svg','/assets/multicash-logo-reverse.svg','/assets/cashplus.svg','/assets/app.js','/assets/hotel-search.js','/assets/public-auth.js','/assets/meta-connect.js'], true)) {
    return false;
}
if (!in_array($path, ['/', '/index.php'], true)) {
    http_response_code(404);
    exit;
}
require __DIR__ . '/index.php';
