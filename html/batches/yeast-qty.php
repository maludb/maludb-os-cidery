<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/features/batches/queries.php';

// Pattern A fragment: the yeast quantity row of the pitch form, defaulted from the production order
// (else the recipe version) for the chosen yeast lot's item. The value stays editable.
$user = require_right('processing.write');
$pdo = db();
$lot = find_yeast_lot_options($pdo)[request_integer('yeast_lot_id') ?? 0] ?? null;
$orderId = request_integer('production_order_id');
$qty = $lot === null ? null : batches_planned_yeast_qty($pdo, (int) $lot['item_id'], $orderId, request_integer('recipe_version_id'));
$text = $qty === null ? request_string('yeast_qty', 20) : rtrim(rtrim(number_format($qty, 4, '.', ''), '0'), '.');
echo view('batches/partials/yeast-qty.php', [
    'qty' => $text, 'unit' => $lot['base_unit_code'] ?? null, 'errors' => [],
    'planned' => $qty === null ? null : ($orderId !== null ? 'production order' : 'recipe'),
]);
