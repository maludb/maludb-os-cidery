<?php
declare(strict_types=1);
// POST /suppliers/{id}/items/save — adds an item the supplier sells or, with supplier_item_id, changes its terms and quote.
// Answers the supplier's Items tab (a fragment of the supplier screen).
require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/features/items/queries.php';
require_once dirname(__DIR__, 2) . '/app/features/suppliers/item-terms.php';

require_post();
verify_csrf();
$user = require_right('purchasing.write');

$id = request_integer('id') ?? not_found('That supplier does not exist.');
$pdo = db();
$supplier = find_supplier($pdo, $id) ?? not_found('That supplier does not exist.');
$unitOptions = supplier_purchase_unit_options($pdo);
$itemOptions = item_options($pdo);
$rowId = request_integer('supplier_item_id');
$before = null;
if ($rowId !== null) {
    $before = find_supplier_item($pdo, $rowId);
    if ($before === null || (int) $before['supplier_id'] !== $id) { not_found('That supplier item does not exist.'); }
}
$itemId = $before !== null ? (int) $before['item_id'] : request_integer('item_id');
$errors = [];
if ($before === null && ($itemId === null || !isset($itemOptions[$itemId]))) { $errors['item_id'] = 'Choose an item.'; $itemId = null; }
[$input, $fieldErrors, $v] = supplier_item_read_post($pdo, $itemId, $unitOptions);
$errors += $fieldErrors;
$input += ['item_id' => (string) ($itemId ?? request_string('item_id', 20)), 'id' => $rowId];

if ($errors === []) {
    try {
        $pdo->beginTransaction();
        if ($before === null) {
            $row = insert_supplier_item($pdo, $id, $itemId, $v['supplier_sku'], $v['purchase_unit_code'], $v['to_base_factor'], $v['last_price'], $v['quoted_on'], $v['lead_time_days'], $v['active']);
            $row = set_supplier_item_po_notes($pdo, (int) $row['id'], $v['po_notes']);
            log_activity($pdo, 'supplier_item_added', 'supplier', $id, $supplier['name'], null, $row, [], 'supplier-view');
        } else {
            $row = update_supplier_item($pdo, $rowId, $v['supplier_sku'], $v['purchase_unit_code'], $v['to_base_factor'], $v['last_price'], $v['quoted_on'], $v['lead_time_days'], $v['active']);
            $row = set_supplier_item_po_notes($pdo, (int) $row['id'], $v['po_notes']);
            log_activity($pdo, 'supplier_item_updated', 'supplier', $id, $supplier['name'], $before, $row, [], 'supplier-view');
        }
        $pdo->commit();
        hx_trigger('supplierChanged');
        $input = [];
    } catch (PDOException $exception) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        if (is_unique_violation($exception)) {
            $errors['item_id'] = 'Already listed — use Edit on its row to change the quote.';
        } else {
            error_log($exception->getMessage());
            $errors['form'] = db_error_message($exception) ?? 'The item could not be saved.';
        }
    }
}
if ($errors !== []) {
    http_response_code(422);
}
header('Vary: HX-Request');
echo view('suppliers/items-tab.php', [
    'supplier' => $supplier, 'items' => find_supplier_items($pdo, $id), 'itemInput' => $input, 'itemErrors' => $errors, 'canEdit' => true,
    'itemOptions' => $itemOptions, 'unitOptions' => $unitOptions,
]);
