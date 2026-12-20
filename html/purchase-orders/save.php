<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/features/purchase-orders/queries.php';
require_once dirname(__DIR__, 2) . '/app/features/purchase-orders/validation.php';
require_once dirname(__DIR__, 2) . '/app/features/purchase-orders/amend.php';
require_once dirname(__DIR__, 2) . '/app/features/premises/queries.php';
require_once dirname(__DIR__, 2) . '/app/features/suppliers/queries.php';

require_post();
verify_csrf();
$user = require_right('purchasing.write');
$pdo = db();

$id = request_integer('id');
$approve = post_bool('approve');
$catalog = purchasing_item_catalog($pdo);
$suppliers = purchasing_supplier_options($pdo);
$premises = premises_options($pdo);
$order = [
    'id' => $id,
    'supplier_id' => request_integer('supplier_id'),
    'premises_id' => request_integer('premises_id'),
    'ordered_on' => post_date('ordered_on'),
    'expected_on' => post_date('expected_on'),
    'notes' => request_string('notes', 2000),
    'shipping_cost' => request_string('shipping_cost', 20),
];
$errors = [];
// An approved order (open or partly received) is changed in place and the change logged (amend.php, db/042):
// its supplier and premises stay as approved, and there is no second approval.
$before = $id !== null ? (find_purchase_order($pdo, $id) ?? not_found('That purchase order does not exist.')) : null;
$amending = $before !== null && in_array($before['status'], PO_AMENDABLE, true);
$existing = [];
if ($amending) {
    $order['supplier_id'] = (int) $before['supplier_id'];
    $order['premises_id'] = (int) $before['premises_id'];
    $order['status'] = $before['status'];
    $order['supplier_name'] = $before['supplier_name'];
    $order['premises_name'] = $before['premises_name'];
    $order['reason'] = request_string('reason', 500);
    $existing = po_amendable_lines($pdo, $id);
    $approve = false;
} else {
    if ($order['supplier_id'] === null || !isset($suppliers[$order['supplier_id']])) { $errors['supplier_id'] = 'Choose a supplier.'; }
    if ($order['premises_id'] === null || !isset($premises[$order['premises_id']])) { $errors['premises_id'] = 'Choose a premises.'; }
}
if ($order['ordered_on'] === false) { $errors['ordered_on'] = 'Use a valid date.'; }
if ($order['expected_on'] === false) { $errors['expected_on'] = 'Use a valid date.'; }
$shipping = post_decimal('shipping_cost');
if ($shipping === false || ($shipping !== null && ($shipping < 0 || $shipping >= 1e12))) { $errors['shipping_cost'] = 'Shipping must be an amount of zero or more.'; }
$shipping = is_float($shipping) ? round($shipping, 2) : 0.0;

$rawLines = is_array($_POST['lines'] ?? null) ? $_POST['lines'] : [];
[$lines, $lineErrors] = validate_po_lines($rawLines, $catalog);
// The supplier's own notes for each item ride on its lines.
$supplierNotes = supplier_item_po_notes($pdo, $order['supplier_id']);
foreach ($lines as $n => $line) {
    $lines[$n]['supplier_notes'] = $supplierNotes[(int) $line['item_id']] ?? null;
}
if ($lines === []) { $errors['lines'] = 'Add at least one line.'; }
if ($amending) {
    [$lines, $amendErrors, $amendLineErrors] = validate_po_amendment($existing, $lines);
    foreach ($amendErrors as $i => $message) { $errors['amend_' . $i] = $message; }
    foreach ($amendLineErrors as $n => $rowErrors) { $lineErrors[$n] = ($lineErrors[$n] ?? []) + $rowErrors; }
    foreach ($lines as $n => $line) {   // what the form needs to show a kept line again
        if ($line['id'] !== null) {
            $lines[$n] += array_intersect_key($existing[$line['id']], array_flip(['on_receipt', 'qty_received_base', 'base_unit_code', 'line_no']));
        }
    }
}
if ($lineErrors !== []) { $errors['line_rows'] = 'Fix the highlighted lines.'; }

if ($before !== null) {
    if ($before['status'] !== 'draft' && !$amending) { $errors['form'] = 'A ' . mb_strtolower(PO_STATUSES[$before['status']] ?? $before['status']) . ' purchase order can no longer be changed.'; }
    $order['number'] = $before['number'];
}

if ($errors === [] && $amending) {
    $header = ['ordered_on' => $order['ordered_on'] ?? $before['ordered_on'], 'expected_on' => $order['expected_on'], 'notes' => $order['notes'] ?: null, 'shipping_cost' => $shipping];
    $changes = po_amendment_changes($before, $header, $existing, $lines, $catalog);
    if ($changes === []) {
        flash('success', 'Nothing was changed on ' . $before['number'] . '.');
        hx_location('/purchase-orders/' . $id);
    }
    try {
        $pdo->beginTransaction();
        $saved = amend_purchase_order($pdo, $before, $existing, $header, $lines, $changes, (int) $user['id'], $order['reason'] ?: null);
        log_activity($pdo, 'po_changed', 'purchase_order', $id, $before['number'], ['status' => $before['status'], 'revision' => (int) $before['revision']],
            $saved, ['changes' => $changes, 'reason' => $order['reason'] ?: null], 'purchase-order-edit');
        $pdo->commit();
        flash('success', 'Purchase order ' . $before['number'] . ' changed: revision ' . $saved['revision'] . ', ' . count($changes) . (count($changes) === 1 ? ' change' : ' changes') . ' logged.'
            . ($saved['status'] === 'closed' ? ' Everything on it is now received, so it is closed.' : ''));
        hx_trigger('purchaseOrdersChanged');
        hx_location('/purchase-orders/' . $id);
    } catch (PDOException | RuntimeException $exception) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        error_log($exception->getMessage());
        $errors['form'] = $exception instanceof PDOException ? (db_error_message($exception) ?? 'The purchase order could not be changed.') : $exception->getMessage();
    }
}

if ($errors === [] && !$amending) {
    try {
        $pdo->beginTransaction();
        $saved = $id === null
            ? insert_purchase_order($pdo, $order['supplier_id'], $order['premises_id'], $order['ordered_on'], $order['expected_on'], $order['notes'] ?: null, (int) $user['id'], $shipping)
            : update_purchase_order($pdo, $id, $order['supplier_id'], $order['premises_id'], $order['ordered_on'], $order['expected_on'], $order['notes'] ?: null, $shipping);
        replace_purchase_order_lines($pdo, (int) $saved['id'], $lines);
        log_activity($pdo, $id === null ? 'po_created' : 'po_updated', 'purchase_order', (int) $saved['id'], $saved['number'],
            $before === null ? null : array_intersect_key($before, $saved), $saved + ['lines' => array_values($lines)], [], $id === null ? 'purchase-order-add' : 'purchase-order-edit');
        // Save and Approve: the draft step is skipped — the same approval, by the same person, in the same transaction.
        if ($approve) {
            $approved = approve_purchase_order($pdo, (int) $saved['id'], (int) $user['id']);
            log_activity($pdo, 'po_approved', 'purchase_order', (int) $saved['id'], $saved['number'], ['status' => 'draft'], $approved, ['with_save' => true], $id === null ? 'purchase-order-add' : 'purchase-order-edit');
        }
        $pdo->commit();
        flash('success', 'Purchase order ' . $saved['number'] . ($approve ? ' saved, approved and open for receiving.' : ' saved as a draft.'));
        hx_trigger('purchaseOrdersChanged');
        hx_location('/purchase-orders/' . $saved['id']);
    } catch (PDOException | RuntimeException $exception) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        error_log($exception->getMessage());
        $errors['form'] = $exception instanceof PDOException ? (db_error_message($exception) ?? 'The purchase order could not be saved.') : $exception->getMessage();
    }
}
http_response_code(422);
render_screen($id ? 'Edit ' . $order['number'] : 'Add Purchase Order', $id ? 'purchase-order-edit' : 'purchase-order-add', view('purchase-orders/partials/form.php', [
    'order' => $order, 'lines' => $lines === [] ? ['n1' => []] : $lines, 'errors' => $errors, 'lineErrors' => $lineErrors,
    'catalog' => $catalog, 'suppliers' => $suppliers, 'premises' => $premises,
]), 'purchase_order', $id);
