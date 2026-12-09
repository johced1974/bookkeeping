<?php
// Local dev server: php -S localhost:8080 dev-router.php  → http://localhost:8080/bookkeeping/
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (preg_match('#^/bookkeeping/assets/(.+)$#', $path, $m) && is_file(__DIR__ . '/assets/' . $m[1])) {
    $types = ['css' => 'text/css', 'js' => 'application/javascript', 'svg' => 'image/svg+xml', 'png' => 'image/png', 'ico' => 'image/x-icon', 'woff2' => 'font/woff2'];
    header('Content-Type: ' . ($types[pathinfo($m[1], PATHINFO_EXTENSION)] ?? 'application/octet-stream'));
    readfile(__DIR__ . '/assets/' . $m[1]);
    return true;
}
if ($path === '/' ) {
    header('Location: /bookkeeping/');
    return true;
}
require __DIR__ . '/index.php';
