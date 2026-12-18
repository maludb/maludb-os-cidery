<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/features/batches/queries.php';

require_once dirname(__DIR__, 2) . '/app/features/batches/validation.php';

// Pattern A fragment: one juice row whose lot select lists released juice lots in a vessel or with stock.
// Added with the Add juice lot button; re-rendered when its lot is chosen so the volume starts at what the
// production order (else the recipe version) calls for of that juice, no more than the lot holds. The volume stays editable.
$user = require_right('processing.write');
$pdo = db();
$n = preg_replace('/[^a-z0-9]/i', '', request_string('n', 20)) ?: 'n' . time();
$juiceLots = find_juice_lot_options($pdo);
$raw = $_GET['juice'][$n] ?? [];
$raw = is_array($raw) ? $raw : [];
$row = [];
$lot = $juiceLots[(int) ($raw['lot_id'] ?? 0)] ?? null;
if ($lot !== null) {
    $row = ['lot_id' => (int) $lot['lot_id'], 'volume_gal' => (string) ($raw['volume_gal'] ?? '')];
    $plan = batches_planned_juice($pdo, request_integer('production_order_id'), request_integer('recipe_version_id'));
    $required = $plan['rows'][(int) $lot['item_id']]['required_l'] ?? null;
    if ($required !== null) {
        $row['volume_gal'] = batches_l_to_volume(min((float) $required, (float) $lot['available_l']));
    }
}
echo view('batches/partials/juice-row.php', ['n' => $n, 'row' => $row, 'juiceLots' => $juiceLots, 'rowErrors' => []]);
