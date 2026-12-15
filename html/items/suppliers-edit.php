<?php
declare(strict_types=1);
// GET /items/{id}/suppliers/edit?supplier_item_id= — the item's Suppliers tab with the form filled for one supplier;
// with no supplier_item_id, the tab with the empty form (what Cancel asks for). A fragment of the item screen, not a screen.
require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/features/items/queries.php';
require_once dirname(__DIR__, 2) . '/app/features/suppliers/item-terms.php';

$user = require_right('purchasing.write');
$id = request_integer('id') ?? not_found('That item does not exist.');
$pdo = db();
$item = find_item($pdo, $id) ?? not_found('That item does not exist.');
$rowId = request_integer('supplier_item_id');
$input = [];
if ($rowId !== null) {
    $row = find_supplier_item($pdo, $rowId);
    if ($row === null || (int) $row['item_id'] !== $id) { not_found('That supplier item does not exist.'); }
    $input = supplier_item_form_values($row);
}
header('Vary: HX-Request');
echo view('items/suppliers-tab.php', ['item' => $item, 'suppliers' => find_item_suppliers($pdo, $id), 'supplierInput' => $input, 'supplierErrors' => [], 'unitOptions' => supplier_purchase_unit_options($pdo), 'canEdit' => true]);
