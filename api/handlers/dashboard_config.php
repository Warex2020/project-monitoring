<?php
declare(strict_types=1);

namespace App;

$cfg = Config::all();

send_json([
    'dashboard'       => $cfg['dashboard']       ?? [],
    'projectSettings' => $cfg['projectSettings'] ?? [],
    'uiSettings'      => $cfg['uiSettings']      ?? [],
    'security'        => [
        'mode'                  => $cfg['security']['mode'] ?? 'private',
        'requireLoginForChanges'=> (bool)($cfg['security']['requireLoginForChanges'] ?? true),
        'provider'              => 'adfs-saml2',
    ],
    'realtime' => [
        'mode'          => 'polling',
        'pollIntervalMs'=> (int)Config::get('uiSettings.refreshInterval', 5000),
    ],
]);
