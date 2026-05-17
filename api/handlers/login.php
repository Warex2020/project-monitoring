<?php
declare(strict_types=1);

namespace App;

$returnTo = $_GET['returnTo'] ?? '/';
if (!is_string($returnTo) || $returnTo === '') {
    $returnTo = '/';
}
// Only allow same-site redirects.
if (preg_match('#^https?://#i', $returnTo)) {
    $host = parse_url($returnTo, PHP_URL_HOST);
    if ($host !== ($_SERVER['HTTP_HOST'] ?? '')) {
        $returnTo = '/';
    }
}
Auth::login($returnTo);
