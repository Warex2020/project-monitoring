<?php
declare(strict_types=1);

namespace App;

final class Config
{
    private static ?array $config = null;
    private static string $configFile;
    private static string $samlFile;

    public static function init(string $baseDir): void
    {
        self::$configFile = $baseDir . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'config.json';
        self::$samlFile   = $baseDir . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'saml.php';
    }

    public static function all(): array
    {
        if (self::$config === null) {
            if (!is_readable(self::$configFile)) {
                throw new \RuntimeException('Configuration file missing: ' . self::$configFile);
            }
            $raw = file_get_contents(self::$configFile);
            $cfg = json_decode($raw, true);
            if (!is_array($cfg)) {
                throw new \RuntimeException('Invalid configuration JSON');
            }
            self::$config = $cfg;
        }
        return self::$config;
    }

    public static function get(string $path, $default = null)
    {
        $node = self::all();
        foreach (explode('.', $path) as $key) {
            if (!is_array($node) || !array_key_exists($key, $node)) {
                return $default;
            }
            $node = $node[$key];
        }
        return $node;
    }

    public static function saml(): array
    {
        if (!is_readable(self::$samlFile)) {
            return [];
        }
        $cfg = require self::$samlFile;
        return is_array($cfg) ? $cfg : [];
    }
}
