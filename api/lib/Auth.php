<?php
declare(strict_types=1);

namespace App;

/**
 * SAML/ADFS authentication wrapper.
 *
 * Uses SimpleSAMLphp when available. Falls back to a development bypass mode
 * controlled by the SAML config (only intended for local non-IIS testing).
 */
final class Auth
{
    private static ?\SimpleSAML\Auth\Simple $sspAuth = null;
    private static bool $sessionStarted = false;

    public static function startSession(): void
    {
        if (self::$sessionStarted || PHP_SESSION_ACTIVE === session_status()) {
            self::$sessionStarted = true;
            return;
        }
        $secure = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
        session_name('projectMonitoringSessionId');
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'secure'   => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        @session_start();
        self::$sessionStarted = true;
    }

    private static function ssp(): ?\SimpleSAML\Auth\Simple
    {
        if (self::$sspAuth !== null) {
            return self::$sspAuth;
        }
        $saml = Config::saml();
        if (empty($saml['simplesamlphp_autoload'])) {
            return null;
        }
        $autoload = $saml['simplesamlphp_autoload'];
        if (!is_file($autoload)) {
            error_log('SimpleSAMLphp autoload not found at ' . $autoload);
            return null;
        }
        require_once $autoload;
        if (!class_exists('\\SimpleSAML\\Auth\\Simple')) {
            error_log('SimpleSAMLphp library loaded but class missing');
            return null;
        }
        $source = $saml['auth_source'] ?? 'default-sp';
        self::$sspAuth = new \SimpleSAML\Auth\Simple($source);
        return self::$sspAuth;
    }

    public static function login(?string $returnTo = null): void
    {
        $saml = Config::saml();
        $ssp  = self::ssp();

        if ($ssp === null) {
            self::devLogin($returnTo);
            return;
        }

        $target = $returnTo ?: ($saml['default_return_to'] ?? '/');
        $ssp->requireAuth([
            'ReturnTo' => self::absoluteUrl($target),
        ]);

        $attributes = $ssp->getAttributes();
        self::storeUserFromAttributes($attributes, $saml);

        self::redirect($target);
    }

    public static function logout(?string $returnTo = null): void
    {
        self::startSession();
        $_SESSION = [];
        $saml = Config::saml();
        $ssp  = self::ssp();
        $target = $returnTo ?: ($saml['default_return_to'] ?? '/');

        if ($ssp !== null && $ssp->isAuthenticated()) {
            $ssp->logout([
                'ReturnTo' => self::absoluteUrl($target),
            ]);
            return;
        }

        @session_destroy();
        self::redirect($target);
    }

    public static function isAuthenticated(): bool
    {
        self::startSession();
        if (!empty($_SESSION['user']['authenticated'])) {
            return true;
        }
        $ssp = self::ssp();
        if ($ssp !== null && $ssp->isAuthenticated()) {
            self::storeUserFromAttributes($ssp->getAttributes(), Config::saml());
            return true;
        }
        return false;
    }

    public static function user(): array
    {
        self::startSession();
        if (!self::isAuthenticated()) {
            return [
                'authenticated' => false,
                'username'      => null,
                'displayName'   => null,
                'role'          => null,
                'groups'        => [],
            ];
        }
        $u = $_SESSION['user'] ?? [];
        return [
            'authenticated' => true,
            'username'      => $u['username'] ?? null,
            'displayName'   => $u['displayName'] ?? ($u['username'] ?? null),
            'role'          => $u['role'] ?? 'user',
            'groups'        => $u['groups'] ?? [],
        ];
    }

    public static function role(): string
    {
        return self::user()['role'] ?? 'guest';
    }

    public static function hasRole(string $role): bool
    {
        $current = self::role();
        if ($role === 'user') {
            return in_array($current, ['user', 'admin'], true);
        }
        return $current === $role;
    }

    public static function requireAuth(): void
    {
        if (!self::isAuthenticated()) {
            http_response_code(401);
            header('Content-Type: application/json');
            echo json_encode([
                'error' => 'authentication_required',
                'code'  => 'AUTH_REQUIRED',
            ]);
            exit;
        }
    }

    public static function requireWriteAuth(): void
    {
        self::requireAuth();
        if (!self::hasRole('user')) {
            http_response_code(403);
            header('Content-Type: application/json');
            echo json_encode([
                'error' => 'forbidden',
                'code'  => 'FORBIDDEN',
            ]);
            exit;
        }
    }

    private static function storeUserFromAttributes(array $attributes, array $saml): void
    {
        self::startSession();

        $usernameClaim    = $saml['claim_username']    ?? 'http://schemas.xmlsoap.org/ws/2005/05/identity/claims/upn';
        $displayNameClaim = $saml['claim_displayname'] ?? 'http://schemas.xmlsoap.org/ws/2005/05/identity/claims/name';
        $groupsClaim      = $saml['claim_groups']      ?? 'http://schemas.xmlsoap.org/claims/Group';
        $emailClaim       = $saml['claim_email']       ?? 'http://schemas.xmlsoap.org/ws/2005/05/identity/claims/emailaddress';

        $username = self::firstAttribute($attributes, [$usernameClaim, 'uid', 'sAMAccountName', $emailClaim]);
        $display  = self::firstAttribute($attributes, [$displayNameClaim, 'displayName', 'cn']) ?? $username;
        $groups   = $attributes[$groupsClaim] ?? ($attributes['memberOf'] ?? []);
        if (!is_array($groups)) {
            $groups = [$groups];
        }

        $role = self::resolveRole($groups, $saml);

        $_SESSION['user'] = [
            'authenticated' => true,
            'username'      => $username,
            'displayName'   => $display,
            'groups'        => $groups,
            'role'          => $role,
            'loginAt'       => time(),
        ];
    }

    private static function resolveRole(array $groups, array $saml): string
    {
        $adminGroups = (array)($saml['admin_groups'] ?? []);
        $userGroups  = (array)($saml['user_groups']  ?? []);

        $normalized = array_map(static fn ($g) => strtolower(trim((string)$g)), $groups);

        foreach ($adminGroups as $g) {
            if (in_array(strtolower(trim((string)$g)), $normalized, true)) {
                return 'admin';
            }
        }
        if (empty($userGroups)) {
            return 'user';
        }
        foreach ($userGroups as $g) {
            if (in_array(strtolower(trim((string)$g)), $normalized, true)) {
                return 'user';
            }
        }
        return 'guest';
    }

    private static function firstAttribute(array $attrs, array $keys): ?string
    {
        foreach ($keys as $k) {
            if ($k === null || $k === '') {
                continue;
            }
            if (isset($attrs[$k]) && $attrs[$k] !== []) {
                $v = is_array($attrs[$k]) ? reset($attrs[$k]) : $attrs[$k];
                if (is_string($v) && $v !== '') {
                    return $v;
                }
            }
        }
        return null;
    }

    private static function devLogin(?string $returnTo): void
    {
        $saml = Config::saml();
        if (empty($saml['dev_mode'])) {
            http_response_code(500);
            header('Content-Type: application/json');
            echo json_encode([
                'error' => 'saml_not_configured',
                'message' => 'SimpleSAMLphp is not configured. Set up config/saml.php or enable dev_mode for testing.',
            ]);
            exit;
        }
        self::startSession();
        $_SESSION['user'] = [
            'authenticated' => true,
            'username'      => $saml['dev_username']    ?? 'dev.user',
            'displayName'   => $saml['dev_displayname'] ?? 'Dev User',
            'groups'        => $saml['dev_groups']      ?? ['dev-admins'],
            'role'          => $saml['dev_role']        ?? 'admin',
            'loginAt'       => time(),
        ];
        self::redirect($returnTo ?: '/');
    }

    private static function redirect(string $target): void
    {
        if (!preg_match('#^https?://#i', $target)) {
            if ($target === '' || $target[0] !== '/') {
                $target = '/' . $target;
            }
        }
        header('Location: ' . $target, true, 302);
        exit;
    }

    private static function absoluteUrl(string $path): string
    {
        if (preg_match('#^https?://#i', $path)) {
            return $path;
        }
        $proto = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') ? 'https' : 'http';
        if (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') {
            $proto = 'https';
        }
        $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
        if ($path === '' || $path[0] !== '/') {
            $path = '/' . $path;
        }
        return $proto . '://' . $host . $path;
    }
}
