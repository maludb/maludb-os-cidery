<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/features/batches/queries.php';

// Pattern A fragment: the juice the production order (else the recipe version) calls for, shown above the juice rows of the pitch form.
$user = require_right('processing.write');
$pdo = db();
echo view('batches/partials/juice-required.php', [
    'plan' => batches_planned_juice($pdo, request_integer('production_order_id'), request_integer('recipe_version_id')),
    'juiceLots' => find_juice_lot_options($pdo),
]);
