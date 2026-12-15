<?php
declare(strict_types=1);
// POST /suppliers/{id}/items/delete (supplier_item_id) — remove an item from what the supplier sells. Refused once the item
// is on one of the supplier's purchase orders (make it inactive instead). Answers the Items tab.
require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/features/items/queries.php';
require_once dirname(__DIR__, 2) . '/app/features/suppliers/item-terms.php';

require_post();
verify_csrf();
$user = require_right('purchasing.write');

$id = request_integer('id') ?? not_found('That supplier does not exist.');
$pdo = db();
$supplier = find_supplier($pdo, $id) ?? not_found('That supplier does not exist.');
$row = find_supplier_item($pdo, request_integer('supplier_item_id') ?? 0);
if ($row === null || (int) $row['supplier_id'] !== $id) { not_found('That supplier item does not exist.'); }
$item = find_item($pdo, (int) $row['item_id']);
$label = $item === null ? 'the item' : $item['code'];
$errors = [];
$orders = supplier_item_order_counts($pdo, $id)[(int) $row['item_id']] ?? 0;
if ($orders > 0) {
    $errors['form'] = $label . ' is on ' . $orders . ' of this supplier\'s purchase order' . ($orders === 1 ? '' : 's') . ', so it cannot be removed. Edit it and turn Active off instead.';
    http_response_code(422);
} else {
    try {
        $pdo->beginTransaction();
        delete_supplier_item($pdo, (int) $row['id']);
        log_activity($pdo, 'supplier_item_removed', 'supplier', $id, $supplier['name'], $row, null, ['item' => $label], 'supplier-view');
        $pdo->commit();
        hx_trigger('supplierChanged');
        emit_action_status(true, ['record_id' => $id, 'did' => 'Removed ' . $label . ' from ' . $supplier['name']]);
    } catch (PDOException $exception) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        error_log($exception->getMessage());
        $errors['form'] = db_error_message($exception) ?? 'The item could not be removed.';
        http_response_code(422);
    }
}
header('Vary: HX-Request');
echo view('suppliers/items-tab.php', [
    'supplier' => $supplier, 'items' => find_supplier_items($pdo, $id), 'itemInput' => [], 'itemErrors' => $errors, 'canEdit' => true,
    'itemOptions' => item_options($pdo), 'unitOptions' => supplier_purchase_unit_options($pdo),
]);
