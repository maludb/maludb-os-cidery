<?php
declare(strict_types=1);
require_once __DIR__ . '/queries.php';

/**
 * Changing an approved purchase order (db/042). An open or partly received order is changed in place — its lines
 * keep their ids, so receipts stay attached — and every save that changes something is one revision in
 * app.purchase_order_changes. Supplier and premises are fixed at approval. A line something was received against
 * (or that a receipt, even a draft one, names) keeps its item, cannot be removed, and cannot be ordered for less
 * than was received. Drafts do not come through here (replace_purchase_order_lines).
 */
const PO_AMENDABLE = ['open', 'partial'];

/** The order's lines by id, each with on_receipt: a receipt line (draft or posted) names it. */
function po_amendable_lines(PDO $pdo, int $purchaseOrderId): array
{
    $onReceipt = $pdo->prepare('SELECT DISTINCT rl.purchase_order_line_id FROM app.goods_receipt_lines rl JOIN app.purchase_order_lines l ON l.id = rl.purchase_order_line_id WHERE l.purchase_order_id = :id');
    $onReceipt->execute(['id' => $purchaseOrderId]);
    $named = array_flip(array_map('intval', $onReceipt->fetchAll(PDO::FETCH_COLUMN)));
    $lines = [];
    foreach (find_purchase_order_lines($pdo, $purchaseOrderId) as $line) {
        $line['on_receipt'] = isset($named[(int) $line['id']]) || (float) $line['qty_received_base'] > 0;
        $lines[(int) $line['id']] = $line;
    }
    return $lines;
}

/**
 * Check the submitted lines (validate_po_lines, each with id or null) against the order's own. Pure.
 * Returns [lines (ids that are not this order's cleared), general errors, errors by row].
 */
function validate_po_amendment(array $existing, array $lines): array
{
    $errors = [];
    $lineErrors = [];
    $kept = [];
    foreach ($lines as $n => $line) {
        $id = $line['id'] ?? null;
        if ($id === null || !isset($existing[$id]) || isset($kept[$id])) {
            $lines[$n]['id'] = null;
            continue;
        }
        $kept[$id] = true;
        $was = $existing[$id];
        if (!$was['on_receipt']) {
            continue;
        }
        if ((int) $line['item_id'] !== (int) $was['item_id']) {
            $lineErrors[$n]['item_id'] = 'This line is on a receipt, so its item cannot change.';
        }
        if (is_numeric($line['qty_ordered']) && $line['to_base_factor'] !== null
            && round((float) $line['qty_ordered'] * (float) $line['to_base_factor'], 4) < round((float) $was['qty_received_base'], 4)) {
            $lineErrors[$n]['qty_ordered'] = 'Already received ' . fmt_qty($was['qty_received_base'], $was['base_unit_code']) . ' — the quantity cannot be less.';
        }
    }
    foreach ($existing as $id => $was) {
        if (!isset($kept[$id]) && $was['on_receipt']) {
            $errors[] = 'Line ' . $was['line_no'] . ' (' . $was['item_code'] . ') is on a receipt and cannot be removed.';
        }
    }
    return [$lines, $errors, $lineErrors];
}

/** What a save would change, for the log: rows of what / from / to, in words. Pure. $header: ordered_on, expected_on, notes, shipping_cost. */
function po_amendment_changes(array $before, array $header, array $existing, array $lines, array $catalog): array
{
    $changes = [];
    $add = static function (string $what, string $from, string $to) use (&$changes): void {
        if ($from !== $to) {
            $changes[] = ['what' => $what, 'from' => $from, 'to' => $to];
        }
    };
    $money = static fn(mixed $v): string => '$' . number_format((float) $v, 2);
    $qty = static fn(mixed $v, string $unit): string => rtrim(rtrim(number_format((float) $v, 4), '0'), '.') . ' ' . $unit;
    $describe = static fn(array $l, string $code): string => $code . ', ' . $qty($l['qty_ordered'], (string) $l['purchase_unit_code']) . ' at ' . fmt_price($l['unit_price']);
    $add('Ordered on', (string) format_date($before['ordered_on']), (string) format_date($header['ordered_on']));
    $add('Expected on', (string) format_date($before['expected_on']), (string) format_date($header['expected_on']));
    $add('Shipping cost', $money($before['shipping_cost']), $money($header['shipping_cost']));
    $add('Notes', trim((string) $before['notes']), trim((string) $header['notes']));
    $kept = [];
    $next = $existing === [] ? 0 : max(array_map(static fn(array $l): int => (int) $l['line_no'], $existing));
    foreach ($lines as $line) {
        $code = (string) ($catalog[(int) $line['item_id']]['code'] ?? '');
        if (($line['id'] ?? null) === null) {
            $changes[] = ['what' => 'Line ' . ++$next . ' added', 'from' => '', 'to' => $describe($line, $code)];
            continue;
        }
        $was = $existing[$line['id']];
        $kept[$line['id']] = true;
        $label = 'Line ' . $was['line_no'] . ' (' . $was['item_code'] . ') ';
        $add($label . 'item', (string) $was['item_code'], $code);
        if (round((float) $was['qty_ordered'], 4) !== round((float) $line['qty_ordered'], 4) || $was['purchase_unit_code'] !== $line['purchase_unit_code']) {
            $add($label . 'quantity', $qty($was['qty_ordered'], $was['purchase_unit_code']), $qty($line['qty_ordered'], (string) $line['purchase_unit_code']));
        }
        if (round((float) $was['unit_price'], 6) !== round((float) $line['unit_price'], 6)) {
            $add($label . 'price', fmt_price($was['unit_price']), fmt_price($line['unit_price']));
        }
        $add($label . 'expected', (string) format_date($was['expected_on']), (string) format_date($line['expected_on']));
    }
    foreach ($existing as $id => $was) {
        if (!isset($kept[$id])) {
            $changes[] = ['what' => 'Line ' . $was['line_no'] . ' removed', 'from' => $describe($was, (string) $was['item_code']), 'to' => ''];
        }
    }
    return $changes;
}

/**
 * Apply a checked change to an open or partly received order and log it as the next revision. Caller owns the
 * transaction. Kept lines keep the item details and supplier notes they were ordered with unless their item
 * changes; line and order statuses are worked out again (an order whose every line is now received closes).
 * Returns the order row: id, number, status, revision.
 */
function amend_purchase_order(PDO $pdo, array $before, array $existing, array $header, array $lines, array $changes, int $userId, ?string $reason): array
{
    $id = (int) $before['id'];
    $head = $pdo->prepare("UPDATE app.purchase_orders SET ordered_on = :ordered_on, expected_on = :expected_on, notes = :notes, shipping_cost = :shipping
        WHERE id = :id AND status IN ('open', 'partial') RETURNING id");
    $head->execute(['id' => $id, 'ordered_on' => $header['ordered_on'], 'expected_on' => $header['expected_on'], 'notes' => $header['notes'],
        'shipping' => number_format((float) $header['shipping_cost'], 2, '.', '')]);
    if ($head->fetchColumn() === false) {
        throw new RuntimeException('Only an open or partly received order can be changed.');
    }
    $update = $pdo->prepare('UPDATE app.purchase_order_lines SET item_id = :item_id, qty_ordered = :qty, purchase_unit_code = :unit, to_base_factor = :factor, unit_price = :price,
        expected_on = :expected_on, item_details = :details, supplier_notes = :notes WHERE id = :id AND purchase_order_id = :po');
    $insert = $pdo->prepare('INSERT INTO app.purchase_order_lines (purchase_order_id, line_no, item_id, qty_ordered, purchase_unit_code, to_base_factor, unit_price, expected_on, item_details, supplier_notes)
        VALUES (:po, :line_no, :item_id, :qty, :unit, :factor, :price, :expected_on, :details, :notes)');
    $kept = [];
    $next = $existing === [] ? 0 : max(array_map(static fn(array $l): int => (int) $l['line_no'], $existing));
    foreach ($lines as $line) {
        $values = ['po' => $id, 'item_id' => $line['item_id'], 'qty' => $line['qty_ordered'], 'unit' => $line['purchase_unit_code'], 'factor' => $line['to_base_factor'],
            'price' => $line['unit_price'], 'expected_on' => $line['expected_on'], 'details' => $line['item_details'] ?? null, 'notes' => $line['supplier_notes'] ?? null];
        if (($line['id'] ?? null) === null) {
            $insert->execute($values + ['line_no' => ++$next]);
            continue;
        }
        $was = $existing[$line['id']];
        $kept[$line['id']] = true;
        if ((int) $was['item_id'] === (int) $line['item_id']) {   // the same item: what was ordered stays said as it was
            $values['details'] = $was['item_details'];
            $values['notes'] = $was['supplier_notes'];
        }
        $update->execute($values + ['id' => $line['id']]);
    }
    $delete = $pdo->prepare('DELETE FROM app.purchase_order_lines WHERE id = :id AND purchase_order_id = :po AND qty_received_base = 0');
    foreach ($existing as $lineId => $was) {
        if (!isset($kept[$lineId])) {
            $delete->execute(['id' => $lineId, 'po' => $id]);
        }
    }
    $pdo->prepare("UPDATE app.purchase_order_lines SET status = CASE WHEN qty_received_base >= qty_ordered_base THEN 'received' WHEN qty_received_base > 0 THEN 'partial' ELSE 'open' END
        WHERE purchase_order_id = :po AND status IN ('open', 'partial', 'received')")->execute(['po' => $id]);
    $order = $pdo->prepare(<<<'SQL'
        UPDATE app.purchase_orders po SET revision = revision + 1, status = CASE
            WHEN NOT EXISTS (SELECT 1 FROM app.purchase_order_lines l WHERE l.purchase_order_id = po.id AND l.status IN ('open', 'partial')) THEN 'closed'
            WHEN EXISTS (SELECT 1 FROM app.purchase_order_lines l WHERE l.purchase_order_id = po.id AND l.qty_received_base > 0) THEN 'partial'
            ELSE 'open' END
        WHERE po.id = :id RETURNING id, number, status, revision
    SQL);
    $order->execute(['id' => $id]);
    $row = $order->fetch();
    $pdo->prepare('INSERT INTO app.purchase_order_changes (purchase_order_id, revision, changed_by, reason, changes) VALUES (:po, :revision, :by, :reason, :changes)')
        ->execute(['po' => $id, 'revision' => $row['revision'], 'by' => $userId, 'reason' => $reason, 'changes' => json_encode($changes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
    return $row;
}

/** The order's change log, newest first: revision, changed_at, changed_by_name, reason, changes (rows of what / from / to). */
function find_purchase_order_changes(PDO $pdo, int $purchaseOrderId): array
{
    $statement = $pdo->prepare('SELECT c.revision, c.changed_at, u.display_name AS changed_by_name, c.reason, c.changes
        FROM app.purchase_order_changes c LEFT JOIN app.users u ON u.id = c.changed_by WHERE c.purchase_order_id = :id ORDER BY c.revision DESC');
    $statement->execute(['id' => $purchaseOrderId]);
    $rows = $statement->fetchAll();
    foreach ($rows as &$row) {
        $row['changes'] = json_decode((string) $row['changes'], true) ?: [];
    }
    return $rows;
}
