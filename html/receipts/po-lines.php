<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/features/receipts/queries.php';
require_once dirname(__DIR__, 2) . '/app/features/receipts/validation.php';
require_once dirname(__DIR__, 2) . '/app/features/purchase-orders/queries.php';
require_once dirname(__DIR__, 2) . '/app/features/premises/queries.php';

// Pattern A fragment: the outstanding lines of the chosen order as receipt lines
// (quantities in the order's purchase units), or one blank line when none is chosen. With an order, the header's
// supplier, premises and receiving location come back too (out-of-band swaps of their rows), set from the order.
$user = require_right('receiving.write');
$pdo = db();
$poId = request_integer('purchase_order_id');
$catalog = purchasing_item_catalog($pdo);
$html = '';
if ($poId !== null) {
    foreach (find_open_po_lines($pdo, $poId) as $poLine) {
        $html .= view('receipts/partials/form-line.php', ['n' => 'p' . $poLine['line_id'], 'catalog' => $catalog, 'lineErrors' => [], 'line' => [
            'purchase_order_line_id' => (int) $poLine['line_id'], 'item_id' => (int) $poLine['item_id'], 'purchase_unit_code' => $poLine['purchase_unit_code'],
            'qty_received' => round(max(0, (float) $poLine['qty_outstanding_base']) / (float) $poLine['to_base_factor'], 3), 'unit_price' => (float) $poLine['unit_price'],
        ]]);
    }
}
echo $html !== '' ? $html : view('receipts/partials/form-line.php', ['n' => 'n1', 'line' => [], 'catalog' => $catalog, 'lineErrors' => []]);

$order = $poId !== null ? find_purchase_order($pdo, $poId) : null;
if ($order !== null) {
    $p = 'receipt-form';
    $oob = static fn(string $name, string $rowHtml): string => str_replace('id="' . field_id($p, $name) . '-row"', 'id="' . field_id($p, $name) . '-row" hx-swap-oob="true"', $rowHtml);
    $premises = premises_options($pdo);
    $locations = receiving_location_options($pdo, (int) $order['premises_id']);
    $location = request_integer('receiving_location_id');
    $location = $location !== null && isset($locations[$location]) ? $location : (count($locations) === 1 ? array_key_first($locations) : '');
    // The same three rows as receipts/partials/form.php.
    echo $oob('supplier_id', form_select($p, 'supplier_id', 'Supplier', purchasing_supplier_options($pdo), (int) $order['supplier_id'], [], ['required' => true, 'blank' => 'Choose a supplier', 'help' => 'Taken from the order when one is chosen.']));
    echo $oob('premises_id', form_select($p, 'premises_id', 'Premises', $premises, (int) $order['premises_id'], [], ['required' => true, 'blank' => count($premises) === 1 ? null : 'Choose a premises']));
    echo $oob('receiving_location_id', form_select($p, 'receiving_location_id', 'Received into', $locations, $location, [], ['required' => true, 'blank' => 'Choose a location']));
}
