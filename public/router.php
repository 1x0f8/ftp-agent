<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    exit;
}

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$path = is_string($path) ? rawurldecode($path) : '';
$routes = [
    '/' => 'index.php',
    '/index.php' => 'index.php',
    '/action.php' => 'action.php',
    '/webhook.php' => 'webhook.php',
    '/worker.php' => 'worker.php',
];

if (!isset($routes[$path])) {
    require dirname(__DIR__) . '/bootstrap.php';
    TinyAgent\Http::securityHeaders();
    TinyAgent\Http::json(['error' => 'Not found.'], 404);
}

require __DIR__ . '/' . $routes[$path];
