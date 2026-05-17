<?php
declare(strict_types=1);

namespace App;

/**
 * Append-only event log used by the polling shim to emulate WebSocket broadcasts.
 *
 * Events live in data/events.log (JSON Lines). Each line has shape:
 *   {"id":12, "ts":1700000000123, "type":"update_step", "data":{...}}
 *
 * Clients poll /api/events?since=<id> to receive everything newer.
 * The log is rotated automatically once it exceeds the configured size,
 * keeping the most recent N entries.
 */
final class EventLog
{
    private const MAX_EVENTS = 500;

    private string $path;
    private string $statePath;

    public function __construct(string $dataDir)
    {
        if (!is_dir($dataDir)) {
            if (!mkdir($dataDir, 0775, true) && !is_dir($dataDir)) {
                throw new \RuntimeException('Cannot create data dir: ' . $dataDir);
            }
        }
        $this->path      = $dataDir . DIRECTORY_SEPARATOR . 'events.log';
        $this->statePath = $dataDir . DIRECTORY_SEPARATOR . 'events.state.json';
    }

    public function append(string $type, array $data): int
    {
        $state = FileStore::readJson($this->statePath, ['lastId' => 0]);
        $nextId = (int)($state['lastId'] ?? 0) + 1;

        $entry = [
            'id'   => $nextId,
            'ts'   => (int)(microtime(true) * 1000),
            'type' => $type,
            'data' => $data,
        ];

        $line = json_encode($entry, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL;
        $fh = fopen($this->path, 'ab');
        if ($fh === false) {
            throw new \RuntimeException('Cannot open event log');
        }
        try {
            flock($fh, LOCK_EX);
            fwrite($fh, $line);
            fflush($fh);
            flock($fh, LOCK_UN);
        } finally {
            fclose($fh);
        }

        FileStore::writeJson($this->statePath, ['lastId' => $nextId]);
        $this->rotateIfNeeded();
        return $nextId;
    }

    public function since(int $sinceId, int $limit = 200): array
    {
        if (!is_file($this->path)) {
            return ['events' => [], 'lastId' => $sinceId];
        }
        $fh = fopen($this->path, 'rb');
        if ($fh === false) {
            return ['events' => [], 'lastId' => $sinceId];
        }

        $events = [];
        $lastId = $sinceId;
        try {
            flock($fh, LOCK_SH);
            while (!feof($fh)) {
                $line = fgets($fh);
                if ($line === false || trim($line) === '') {
                    continue;
                }
                $entry = json_decode($line, true);
                if (!is_array($entry) || !isset($entry['id'])) {
                    continue;
                }
                $id = (int)$entry['id'];
                if ($id > $sinceId) {
                    $events[] = $entry;
                    if ($id > $lastId) {
                        $lastId = $id;
                    }
                }
            }
            flock($fh, LOCK_UN);
        } finally {
            fclose($fh);
        }

        if (count($events) > $limit) {
            $events = array_slice($events, -$limit);
        }
        return ['events' => $events, 'lastId' => $lastId];
    }

    public function lastId(): int
    {
        $state = FileStore::readJson($this->statePath, ['lastId' => 0]);
        return (int)($state['lastId'] ?? 0);
    }

    private function rotateIfNeeded(): void
    {
        if (!is_file($this->path)) {
            return;
        }
        $lines = @file($this->path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return;
        }
        if (count($lines) <= self::MAX_EVENTS) {
            return;
        }
        $keep = array_slice($lines, -self::MAX_EVENTS);
        $tmp = $this->path . '.tmp-' . bin2hex(random_bytes(4));
        file_put_contents($tmp, implode(PHP_EOL, $keep) . PHP_EOL, LOCK_EX);
        @rename($tmp, $this->path);
    }
}
