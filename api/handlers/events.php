<?php
declare(strict_types=1);

namespace App;

$since = isset($_GET['since']) ? (int)$_GET['since'] : 0;
$wait  = isset($_GET['wait'])  ? max(0, min(15, (int)$_GET['wait'])) : 0;

$events = singleton_events();

// Lightweight long-poll: release as soon as new events arrive, otherwise
// time out after $wait seconds. We sleep in short intervals to keep the
// IIS request thread from holding too long when clients disappear.
$result = $events->since($since);
if ($wait > 0 && empty($result['events'])) {
    $deadline = microtime(true) + $wait;
    while (microtime(true) < $deadline) {
        usleep(500_000);
        if (connection_aborted()) {
            break;
        }
        if ($events->lastId() > $since) {
            $result = $events->since($since);
            break;
        }
    }
}

send_json([
    'events'    => $result['events'],
    'lastId'    => $result['lastId'],
    'serverTs'  => (int)(microtime(true) * 1000),
]);
