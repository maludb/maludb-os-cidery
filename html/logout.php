<?php
declare(strict_types=1);
require_once dirname(__DIR__) . '/app/bootstrap.php';
require_post();
verify_csrf();
logout_user();
// Beside the kernel: to the launcher page itself, not the kernel's root. The root takes a signed-in person straight
// into their default (or only) application — which would be this one again, signed back in a second after leaving.
header('Location: ' . (os_enabled() ? rtrim(os_launcher_url(), '/') . '/launcher' : '/login'), true, 303);
