<?php
declare(strict_types=1);
require_once __DIR__ . '/queries.php';

/**
 * The supplier-item form (db/029), shared by the supplier's Items tab and the item's Suppliers tab: what a supplier sells an
 * item as — SKU, purchase unit, the quoted price per purchase unit and the date of the quote, lead time, notes for its purchase orders (db/040), active.
 * Returns [input (the strings, to show again), errors, values (typed, for insert_supplier_item / update_supplier_item)].
 * A price with no date is quoted today; a date with no price is dropped.
 */
function supplier_item_read_post(PDO $pdo, ?int $itemId, array $unitOptions): array
{
    $input = [
        'supplier_sku' => request_string('supplier_sku', 60),
        'purchase_unit_code' => request_string('purchase_unit_code', 20),
        'to_base_factor' => request_string('to_base_factor', 20),
        'last_price' => request_string('last_price', 20),
        'quoted_on' => request_string('quoted_on', 10),
        'lead_time_days' => request_string('lead_time_days', 10),
        'po_notes' => request_string('po_notes', 1000),
        'active' => !isset($_POST['active']) || post_bool('active'),
    ];
    $errors = [];
    if (!in_options($input['purchase_unit_code'], $unitOptions)) { $errors['purchase_unit_code'] = 'Choose a purchase unit.'; }
    $factor = post_decimal('to_base_factor');
    if ($factor === false || ($factor !== null && $factor <= 0)) { $errors['to_base_factor'] = 'Base units per purchase unit must be greater than 0.'; }
    elseif ($factor === null && $itemId !== null && !isset($errors['purchase_unit_code'])) {
        $factor = supplier_unit_factor($pdo, $itemId, $input['purchase_unit_code']);
        if ($factor === null) { $errors['to_base_factor'] = 'Enter the base units per purchase unit.'; }
    }
    $price = post_decimal('last_price');
    if ($price === false || ($price !== null && $price < 0)) { $errors['last_price'] = 'Quoted price must be a number, 0 or more.'; $price = null; }
    $quotedOn = post_date('quoted_on');
    if ($quotedOn === false) { $errors['quoted_on'] = 'Quote date must be a date.'; $quotedOn = null; }
    elseif ($quotedOn !== null && $quotedOn > date('Y-m-d')) { $errors['quoted_on'] = 'Quote date cannot be in the future.'; }
    if ($price === null) { $quotedOn = null; }
    elseif ($quotedOn === null && !isset($errors['quoted_on'])) { $quotedOn = date('Y-m-d'); }
    $lead = null;
    if ($input['lead_time_days'] !== '') {
        if (!ctype_digit($input['lead_time_days'])) { $errors['lead_time_days'] = 'Lead time must be a whole number of days, 0 or more.'; }
        else { $lead = (int) $input['lead_time_days']; }
    }
    return [$input, $errors, [
        'supplier_sku' => $input['supplier_sku'] ?: null, 'purchase_unit_code' => $input['purchase_unit_code'], 'to_base_factor' => $factor === null || $factor === false ? null : (float) $factor,
        'last_price' => $price, 'quoted_on' => $quotedOn, 'lead_time_days' => $lead, 'active' => $input['active'], 'po_notes' => $input['po_notes'] ?: null,
    ]];
}

/** A stored supplier item as the form's strings (the Edit button's answer). */
function supplier_item_form_values(array $row): array
{
    return [
        'id' => (int) $row['id'], 'item_id' => (int) $row['item_id'], 'supplier_id' => (int) $row['supplier_id'], 'supplier_sku' => (string) ($row['supplier_sku'] ?? ''),
        'purchase_unit_code' => $row['purchase_unit_code'], 'to_base_factor' => items_plain_number($row['to_base_factor']),
        'last_price' => items_plain_number($row['last_price']), 'quoted_on' => (string) ($row['quoted_on'] ?? ''),
        'lead_time_days' => (string) ($row['lead_time_days'] ?? ''), 'po_notes' => (string) ($row['po_notes'] ?? ''), 'active' => (bool) $row['active'],
    ];
}

/** "$0.41082 / ea · quoted Jun 1, 2026" for a supplier-item row, or '' with no price. */
function supplier_item_quote_text(array $row): string
{
    if ($row['last_price'] === null) {
        return '';
    }
    return fmt_price($row['last_price']) . ' / ' . $row['purchase_unit_code'] . (($row['quoted_on'] ?? null) !== null ? ' · quoted ' . format_date($row['quoted_on']) : '');
}

/** How many of the supplier's purchase orders (any status) carry each item: item_id => count. A listed item with none can be removed. */
function supplier_item_order_counts(PDO $pdo, int $supplierId): array
{
    $statement = $pdo->prepare('SELECT pol.item_id, count(DISTINCT po.id) FROM app.purchase_order_lines pol JOIN app.purchase_orders po ON po.id = pol.purchase_order_id
        WHERE po.supplier_id = :s GROUP BY pol.item_id');
    $statement->execute(['s' => $supplierId]);
    return array_map('intval', $statement->fetchAll(PDO::FETCH_KEY_PAIR));
}

function delete_supplier_item(PDO $pdo, int $id): void
{
    $pdo->prepare('DELETE FROM app.supplier_items WHERE id = :id')->execute(['id' => $id]);
}
