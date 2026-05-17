<?php
declare(strict_types=1);

namespace App;

send_json([
    'status'    => 'ok',
    'time'      => gmdate('c'),
    'php'       => PHP_VERSION,
    'authProvider' => 'adfs-saml2',
]);
