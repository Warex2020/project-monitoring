<?php
declare(strict_types=1);

namespace App;

$user = Auth::user();

send_json([
    'authenticated' => $user['authenticated'],
    'requiresAuth'  => (bool)Config::get('security.requireLoginForChanges', true),
    'username'      => $user['username'],
    'displayName'   => $user['displayName'],
    'role'          => $user['role'],
    'csrfToken'     => Csrf::token(),
    'sessionId'     => session_id() ?: null,
]);
