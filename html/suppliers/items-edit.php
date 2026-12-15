<?php
declare(strict_types=1);
// GET /suppliers/{id}/items/edit?supplier_item_id= — the Items tab with the form filled for one listed item;
// with no supplier_item_id, the tab with the empty form (what Cancel asks for). A fragment of the supplier screen, not a screen.
require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/features/items/queries.php';
require_once dirname(__DIR__, 2) . '/app/features/suppliers/item-terms.php';

$user = require_right('purchasing.write');
$id = request_integer('id') ?? not_found('That supplier does not exist.');
$pdo = db();
$supplier = find_supplier($pdo, $id) ?? not_found('That supplier does not exist.');
$rowId = request_integer('supplier_item_id');
$input = [];
if ($rowId !== null) {
    $row = find_supplier_item($pdo, $rowId);
    if ($row === null || (int) $row['supplier_id'] !== $id) { not_found('That supplier item does not exist.'); }
    $input = supplier_item_form_values($row);
}
header('Vary: HX-Request');
echo view('suppliers/items-tab.php', [
    'supplier' => $supplier, 'items' => find_supplier_items($pdo, $id), 'itemInput' => $input, 'itemErrors' => [], 'canEdit' => true,
    'itemOptions' => item_options($pdo), 'unitOptions' => supplier_purchase_unit_options($pdo),
]);
