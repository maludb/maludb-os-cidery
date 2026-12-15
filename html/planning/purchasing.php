<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/features/planning/projection.php';

$user = require_right('purchasing.read');
$level = request_string('demand', 10);
$level = isset(PLANNING_LEVELS[$level]) ? $level : 'standing';
$projection = planning_projection(db(), $level);
log_screen_entered('planning-purchasing');
render_screen('Suggested purchases', 'planning-purchasing', view('planning/purchasing.php', ['p' => $projection, 'user' => $user, 'canPrice' => user_has_right($user, 'sales.write')]));
