<?php
declare(strict_types=1);

namespace App;

final class Csrf
{
    public static function token(): string
    {
        Auth::startSession();
        if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }

    public static function validate(?string $provided): bool
    {
        Auth::startSession();
        if (empty($_SESSION['csrf_token']) || !is_string($provided)) {
            return false;
        }
        return hash_equals($_SESSION['csrf_token'], $provided);
    }

    public static function requireValid(?string $provided): void
    {
        if (!self::validate($provided)) {
            http_response_code(403);
            header('Content-Type: application/json');
            echo json_encode([
                'error' => 'invalid_csrf_token',
                'code'  => 'CSRF_FAILED',
            ]);
            exit;
        }
    }
}
