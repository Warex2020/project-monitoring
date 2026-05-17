<?php
declare(strict_types=1);

namespace App;

final class IpFilter
{
    public static function clientIp(): string
    {
        $candidates = [
            $_SERVER['HTTP_X_FORWARDED_FOR'] ?? null,
            $_SERVER['HTTP_X_REAL_IP'] ?? null,
            $_SERVER['REMOTE_ADDR'] ?? null,
        ];
        foreach ($candidates as $value) {
            if (!$value) {
                continue;
            }
            $first = trim(explode(',', $value)[0]);
            if (filter_var($first, FILTER_VALIDATE_IP)) {
                return $first;
            }
        }
        return '0.0.0.0';
    }

    public static function isAllowed(string $ip, array $allowedList): bool
    {
        if (empty($allowedList)) {
            return true;
        }
        foreach ($allowedList as $entry) {
            if ($entry === 'localhost' && in_array($ip, ['127.0.0.1', '::1'], true)) {
                return true;
            }
            if (strpos($entry, '/') !== false) {
                if (self::cidrMatch($ip, $entry)) {
                    return true;
                }
                continue;
            }
            if (hash_equals($entry, $ip)) {
                return true;
            }
        }
        return false;
    }

    private static function cidrMatch(string $ip, string $cidr): bool
    {
        [$subnet, $bits] = array_pad(explode('/', $cidr, 2), 2, null);
        if ($subnet === null || $bits === null) {
            return false;
        }
        $bits = (int)$bits;
        $ipBin = @inet_pton($ip);
        $subnetBin = @inet_pton($subnet);
        if ($ipBin === false || $subnetBin === false || strlen($ipBin) !== strlen($subnetBin)) {
            return false;
        }
        $len = strlen($ipBin);
        $maxBits = $len * 8;
        if ($bits < 0 || $bits > $maxBits) {
            return false;
        }
        $bytes = intdiv($bits, 8);
        $remainder = $bits % 8;
        if ($bytes > 0 && strncmp($ipBin, $subnetBin, $bytes) !== 0) {
            return false;
        }
        if ($remainder === 0) {
            return true;
        }
        $mask = chr((0xff << (8 - $remainder)) & 0xff);
        return (ord($ipBin[$bytes]) & ord($mask)) === (ord($subnetBin[$bytes]) & ord($mask));
    }
}
