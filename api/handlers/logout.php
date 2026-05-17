<?php
declare(strict_types=1);

namespace App;

$returnTo = $_GET['returnTo'] ?? '/';
if (!is_string($returnTo) || $returnTo === '') {
    $returnTo = '/';
}
Auth::logout($returnTo);
