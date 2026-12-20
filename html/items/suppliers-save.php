<?php
declare(strict_types=1);
// POST /items/{id}/suppliers/save — links the item to a supplier that sells it or, with supplier_item_id, changes that
// supplier's terms and quote. The same rows as the supplier's Items tab (app.supplier_items). Answers the item's Suppliers tab.
require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/features/items/queries.php';
require_once dirname(__DIR__, 2) . '/app/features/suppliers/item-terms.php';

require_post();
verify_csrf();
$user = require_right('purchasing.write');

$id = request_integer('id') ?? not_found('That item does not exist.');
$pdo = db();
$item = find_item($pdo, $id) ?? not_found('That item does not exist.');
$unitOptions = supplier_purchase_unit_options($pdo);
$rowId = request_integer('supplier_item_id');
$before = null;
if ($rowId !== null) {
    $before = find_supplier_item($pdo, $rowId);
    if ($before === null || (int) $before['item_id'] !== $id) { not_found('That supplier item does not exist.'); }
}
$supplierId = $before !== null ? (int) $before['supplier_id'] : request_integer('supplier_id');
$supplier = $supplierId === null ? null : find_supplier($pdo, $supplierId);
$errors = [];
if ($supplier === null) { $errors['supplier_id'] = 'Choose a supplier.'; }
[$input, $fieldErrors, $v] = supplier_item_read_post($pdo, $id, $unitOptions);
$errors += $fieldErrors;
$input += ['supplier_id' => $supplier === null ? null : (int) $supplier['id'], 'id' => $rowId];

if ($errors === []) {
    try {
        $pdo->beginTransaction();
        if ($before === null) {
            $row = insert_supplier_item($pdo, (int) $supplier['id'], $id, $v['supplier_sku'], $v['purchase_unit_code'], $v['to_base_factor'], $v['last_price'], $v['quoted_on'], $v['lead_time_days'], $v['active']);
            $row = set_supplier_item_po_notes($pdo, (int) $row['id'], $v['po_notes']);
            log_activity($pdo, 'supplier_item_added', 'item', $id, $item['code'], null, $row + ['supplier' => $supplier['name']], [], 'item-view');
        } else {
            $row = update_supplier_item($pdo, $rowId, $v['supplier_sku'], $v['purchase_unit_code'], $v['to_base_factor'], $v['last_price'], $v['quoted_on'], $v['lead_time_days'], $v['active']);
            $row = set_supplier_item_po_notes($pdo, (int) $row['id'], $v['po_notes']);
            log_activity($pdo, 'supplier_item_updated', 'item', $id, $item['code'], $before, $row + ['supplier' => $supplier['name']], [], 'item-view');
        }
        $pdo->commit();
        hx_trigger('itemChanged');
        $input = [];
    } catch (PDOException $exception) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        if (is_unique_violation($exception)) {
            $errors['supplier_id'] = 'That supplier already lists this item — use Edit on its row to change the quote.';
        } else {
            error_log($exception->getMessage());
            $errors['form'] = db_error_message($exception) ?? 'The supplier could not be saved.';
        }
    }
}
if ($errors !== []) {
    http_response_code(422);
}
header('Vary: HX-Request');
echo view('items/suppliers-tab.php', ['item' => $item, 'suppliers' => find_item_suppliers($pdo, $id), 'supplierInput' => $input, 'supplierErrors' => $errors, 'unitOptions' => $unitOptions, 'canEdit' => true]);
