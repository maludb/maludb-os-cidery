<?php
declare(strict_types=1);
// GET /settings/client/logo — the company's logo (db/044), for the preview on Setup, Organization.
require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/features/settings/queries.php';

$user = require_right('cidery.admin');
$logo = find_client_logo(db()) ?? not_found('No logo is stored.');
header('Content-Type: ' . $logo[0]);
header('Content-Length: ' . strlen($logo[1]));
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
echo $logo[1];
