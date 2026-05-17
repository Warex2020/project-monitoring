<?php
declare(strict_types=1);

namespace App;

if (PHP_VERSION_ID < 70400) {
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(['error' => 'php_version_too_old', 'required' => '7.4+']);
    exit;
}

define('APP_BASE_DIR', dirname(__DIR__));
define('APP_DATA_DIR', APP_BASE_DIR . DIRECTORY_SEPARATOR . 'data');

spl_autoload_register(static function (string $class): void {
    $prefix = 'App\\';
    if (strpos($class, $prefix) !== 0) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $file = __DIR__ . DIRECTORY_SEPARATOR . 'lib' . DIRECTORY_SEPARATOR . str_replace('\\', DIRECTORY_SEPARATOR, $relative) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

Config::init(APP_BASE_DIR);
Auth::startSession();

// CORS / headers — IIS may set these too, but keep a safe default.
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '') {
    $allowed = (array)Config::get('security.allowedOrigins', []);
    if (in_array($origin, $allowed, true) || $allowed === ['*']) {
        header('Access-Control-Allow-Origin: ' . $origin);
        header('Access-Control-Allow-Credentials: true');
        header('Vary: Origin');
    }
}
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: strict-origin-when-cross-origin');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type, X-CSRF-Token, Accept');
    http_response_code(204);
    exit;
}

// IP allow-list (skipped for login/logout/health to keep ADFS reachable).
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/';
$bypassPaths = ['/api/login', '/api/logout', '/api/health', '/api/auth-status'];
if (!in_array(rtrim($path, '/'), $bypassPaths, true)) {
    $allowed = (array)Config::get('allowedIps', []);
    if (!empty($allowed)) {
        $ip = IpFilter::clientIp();
        if (!IpFilter::isAllowed($ip, $allowed)) {
            http_response_code(403);
            header('Content-Type: application/json');
            echo json_encode([
                'error' => 'ip_not_allowed',
                'code'  => 'IP_FORBIDDEN',
                'ip'    => $ip,
            ]);
            exit;
        }
    }
}

// Helpers available globally for handlers.
function read_json_body(): array
{
    $raw = file_get_contents('php://input');
    if (!is_string($raw) || $raw === '') {
        return [];
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

function send_json(array $payload, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

function csrf_from_request(): ?string
{
    $headers = function_exists('getallheaders') ? getallheaders() : [];
    foreach ($headers as $name => $value) {
        if (strcasecmp((string)$name, 'X-CSRF-Token') === 0) {
            return (string)$value;
        }
    }
    if (isset($_SERVER['HTTP_X_CSRF_TOKEN'])) {
        return (string)$_SERVER['HTTP_X_CSRF_TOKEN'];
    }
    $body = read_json_body();
    if (isset($body['csrfToken']) && is_string($body['csrfToken'])) {
        return $body['csrfToken'];
    }
    return null;
}

function singleton_events(): EventLog
{
    static $events = null;
    if ($events === null) {
        $events = new EventLog(APP_DATA_DIR);
    }
    return $events;
}

function singleton_projects(): Projects
{
    static $svc = null;
    if ($svc === null) {
        $svc = new Projects(APP_BASE_DIR, singleton_events());
    }
    return $svc;
}
