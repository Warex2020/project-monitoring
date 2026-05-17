<?php
declare(strict_types=1);

/**
 * Front controller for /api/*.
 *
 * The IIS URL Rewrite module forwards every /api/<verb> request here.
 * We resolve $route from PATH_INFO or the rewritten URL and dispatch to
 * a matching handler in api/handlers/.
 */

namespace App;

require_once __DIR__ . '/bootstrap.php';

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$path   = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/';
$path   = '/' . ltrim($path, '/');

// Strip a leading /api so handlers can match by relative path.
if (strpos($path, '/api/') === 0) {
    $route = substr($path, strlen('/api'));
} elseif ($path === '/api') {
    $route = '/';
} else {
    $route = $path;
}
$route = rtrim($route, '/') ?: '/';

// Allow ?route= override (handy when URL rewrite is not active yet).
if (isset($_GET['route']) && is_string($_GET['route'])) {
    $route = '/' . ltrim($_GET['route'], '/');
}

try {
    switch (true) {
        case $route === '/auth-status' && $method === 'GET':
            require __DIR__ . '/handlers/auth_status.php';
            break;

        case $route === '/login' && $method === 'GET':
            require __DIR__ . '/handlers/login.php';
            break;

        case $route === '/logout' && ($method === 'GET' || $method === 'POST'):
            require __DIR__ . '/handlers/logout.php';
            break;

        case $route === '/dashboard-config' && $method === 'GET':
            require __DIR__ . '/handlers/dashboard_config.php';
            break;

        case $route === '/projects':
            require __DIR__ . '/handlers/projects.php';
            break;

        case preg_match('#^/projects/([A-Za-z0-9_-]{1,64})$#', $route, $m):
            $_GET['id'] = $m[1];
            require __DIR__ . '/handlers/projects.php';
            break;

        case $route === '/steps':
            require __DIR__ . '/handlers/steps.php';
            break;

        case preg_match('#^/steps/([A-Za-z0-9_-]{1,64})$#', $route, $m):
            $_GET['id'] = $m[1];
            require __DIR__ . '/handlers/steps.php';
            break;

        case $route === '/events' && $method === 'GET':
            require __DIR__ . '/handlers/events.php';
            break;

        case $route === '/health' && $method === 'GET':
            require __DIR__ . '/handlers/health.php';
            break;

        default:
            http_response_code(404);
            header('Content-Type: application/json');
            echo json_encode(['error' => 'not_found', 'route' => $route, 'method' => $method]);
    }
} catch (ValidationException $e) {
    http_response_code(400);
    header('Content-Type: application/json');
    echo json_encode([
        'error' => 'validation_failed',
        'code'  => 'VALIDATION_ERROR',
        'message' => $e->getMessage(),
    ]);
} catch (\Throwable $e) {
    error_log('[api] ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode([
        'error' => 'server_error',
        'code'  => 'SERVER_ERROR',
        'message' => $e->getMessage(),
    ]);
}
