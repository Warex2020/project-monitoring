<?php
declare(strict_types=1);

namespace App;

final class FileStore
{
    public static function readJson(string $path, $default = [])
    {
        if (!is_readable($path)) {
            return $default;
        }
        $fh = fopen($path, 'rb');
        if ($fh === false) {
            return $default;
        }
        try {
            if (!flock($fh, LOCK_SH)) {
                return $default;
            }
            $data = stream_get_contents($fh);
            flock($fh, LOCK_UN);
        } finally {
            fclose($fh);
        }
        if ($data === false || $data === '') {
            return $default;
        }
        $decoded = json_decode($data, true);
        return is_array($decoded) ? $decoded : $default;
    }

    public static function writeJson(string $path, array $data, bool $backup = false): void
    {
        $dir = dirname($path);
        if (!is_dir($dir)) {
            if (!mkdir($dir, 0775, true) && !is_dir($dir)) {
                throw new \RuntimeException('Cannot create directory: ' . $dir);
            }
        }

        if ($backup && is_file($path)) {
            $backupPath = $path . '.backup-' . (string)(int)(microtime(true) * 1000);
            @copy($path, $backupPath);
            self::pruneBackups($path, 10);
        }

        $tmp = $path . '.tmp-' . bin2hex(random_bytes(6));
        $fh = fopen($tmp, 'wb');
        if ($fh === false) {
            throw new \RuntimeException('Cannot open temp file for writing: ' . $tmp);
        }
        try {
            if (!flock($fh, LOCK_EX)) {
                throw new \RuntimeException('Cannot lock temp file');
            }
            $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($json === false) {
                throw new \RuntimeException('JSON encode failed: ' . json_last_error_msg());
            }
            if (fwrite($fh, $json) === false) {
                throw new \RuntimeException('Write failed');
            }
            fflush($fh);
            flock($fh, LOCK_UN);
        } finally {
            fclose($fh);
        }

        if (!rename($tmp, $path)) {
            @unlink($tmp);
            throw new \RuntimeException('Atomic rename failed: ' . $tmp . ' -> ' . $path);
        }
    }

    private static function pruneBackups(string $path, int $keep): void
    {
        $pattern = $path . '.backup-*';
        $files = glob($pattern) ?: [];
        if (count($files) <= $keep) {
            return;
        }
        sort($files);
        $removeCount = count($files) - $keep;
        for ($i = 0; $i < $removeCount; $i++) {
            @unlink($files[$i]);
        }
    }
}
