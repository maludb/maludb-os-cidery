<?php /** @var array $item  one item's totals  @var array $lots  its v_lot_balances rows with supplier, receipt and purchase order  @var bool $open */
$id = (int) $item['item_id'];
$r = 'inventory-item-row-' . $id;
$kind = inventory_unit_kind($item['item_class']);
$unit = $item['base_unit_code'];
$stockUnit = $item['stock_unit_code'] ?? null;
$soon = (new DateTimeImmutable(today()))->modify('+30 days')->format('Y-m-d');
$expiring = $item['expires_on'] !== null && $item['expires_on'] < $soon;
$count = (int) $item['lot_count'];
?>
<tr id="<?= e($r) ?>" class="inventory-item-row" role="button" data-bs-toggle="collapse" data-bs-target="#<?= e($r) ?>-lots" aria-expanded="<?= $open ? 'true' : 'false' ?>" aria-controls="<?= e($r) ?>-lots" title="Show the lots and purchase orders that make up this quantity">
    <td id="<?= e($r) ?>-item"><i class="feather-chevron-down me-2 text-muted"></i><a <?= nav_attrs('/items/' . $id) ?>><?= e($item['item_name']) ?></a> <small class="text-muted"><?= e($item['item_code']) ?></small></td>
    <td id="<?= e($r) ?>-lots-count"><?= e($count) ?> <?= $count === 1 ? 'lot' : 'lots' ?></td>
    <td id="<?= e($r) ?>-on-hand" class="fw-semibold"><?= fmt_stock_qty_html($item['qty_on_hand'], $unit, $stockUnit, 1, $kind) ?></td>
    <td id="<?= e($r) ?>-allocated"><?= fmt_stock_qty_html($item['qty_allocated'], $unit, $stockUnit, 1, $kind) ?></td>
    <td id="<?= e($r) ?>-available"><?= fmt_stock_qty_html($item['qty_available'], $unit, $stockUnit, 1, $kind) ?></td>
    <td id="<?= e($r) ?>-expires" class="<?= $expiring ? 'text-danger' : '' ?>"><?= e(format_date($item['expires_on'])) ?></td>
    <td id="<?= e($r) ?>-unit-cost" class="text-end"><?= $item['avg_cost_base'] === null ? '' : e(fmt_stock_unit_cost((float) $item['avg_cost_base'] - (float) $item['avg_shipping_base'], $unit, $stockUnit, $kind)) ?></td>
    <td id="<?= e($r) ?>-unit-cost-shipped" class="text-end"><?= $item['avg_cost_base'] === null ? '' : e(fmt_stock_unit_cost($item['avg_cost_base'], $unit, $stockUnit, $kind)) ?></td>
    <td id="<?= e($r) ?>-value" class="text-end"><?= e('$' . number_format((float) $item['value_at_lot_cost'], 2)) ?></td>
</tr>
<tr id="<?= e($r) ?>-lots-row" class="inventory-item-lots-row">
    <td colspan="9" class="p-0 border-0">
        <div class="collapse<?= $open ? ' show' : '' ?>" id="<?= e($r) ?>-lots">
            <div class="table-responsive bg-light px-4 py-3 border-bottom">
                <table class="table table-sm mb-0" id="<?= e($r) ?>-lots-table">
                    <thead><tr><th>Lot</th><th>Location</th><th>On hand</th><th>Allocated</th><th>Available</th><th>Received</th><th>Supplier</th><th>Purchase order</th><th>Receipt</th><th>Expires</th><th class="text-end">Unit cost</th><th class="text-end">With shipping</th><th class="text-end">Value</th></tr></thead>
                    <tbody>
                    <?php foreach ($lots as $lot): $key = $id . '-' . (int) $lot['lot_id'] . '-' . (int) $lot['location_id']; $l = 'inventory-lot-row-' . $key; ?>
                        <tr id="<?= e($l) ?>">
                            <td id="<?= e($l) ?>-lot"><a <?= nav_attrs('/lots/' . (int) $lot['lot_id']) ?>><?= status_dot(status_color($lot['quality_status'])) ?><span><?= e($lot['lot_number']) ?></span></a></td>
                            <td id="<?= e($l) ?>-location"><?= e($lot['location_name']) ?> <small class="text-muted"><?= e(humanize($lot['tax_state'])) ?></small></td>
                            <td id="<?= e($l) ?>-on-hand" class="fw-semibold"><?= fmt_stock_qty_html($lot['qty_on_hand'], $unit, $stockUnit, 1, $kind) ?></td>
                            <td id="<?= e($l) ?>-allocated"><?= fmt_stock_qty_html($lot['qty_allocated'], $unit, $stockUnit, 1, $kind) ?></td>
                            <td id="<?= e($l) ?>-available"><?= fmt_stock_qty_html($lot['qty_available'], $unit, $stockUnit, 1, $kind) ?></td>
                            <td id="<?= e($l) ?>-received"><?= e(format_date($lot['received_on'] ?? $lot['produced_on'])) ?></td>
                            <td id="<?= e($l) ?>-supplier"><?= e($lot['supplier_name']) ?></td>
                            <td id="<?= e($l) ?>-purchase-order"><?php if ($lot['purchase_order_id'] !== null): ?><a <?= nav_attrs('/purchase-orders/' . (int) $lot['purchase_order_id']) ?>><?= e($lot['purchase_order_number']) ?></a><?php elseif ($lot['receipt_id'] !== null): ?><span class="text-muted">No order</span><?php endif; ?></td>
                            <td id="<?= e($l) ?>-receipt"><?php if ($lot['receipt_id'] !== null): ?><a <?= nav_attrs('/receipts/' . (int) $lot['receipt_id']) ?>><?= e($lot['receipt_number']) ?></a><?php endif; ?></td>
                            <td id="<?= e($l) ?>-expires" class="<?= $lot['expires_on'] !== null && $lot['expires_on'] < $soon ? 'text-danger' : '' ?>"><?= e(format_date($lot['expires_on'])) ?></td>
                            <td id="<?= e($l) ?>-unit-cost" class="text-end"><?= e(fmt_stock_unit_cost((float) $lot['unit_cost_base'] - (float) $lot['shipping_per_base'], $unit, $stockUnit, $kind)) ?></td>
                            <td id="<?= e($l) ?>-unit-cost-shipped" class="text-end"><?= e(fmt_stock_unit_cost($lot['unit_cost_base'], $unit, $stockUnit, $kind)) ?></td>
                            <td id="<?= e($l) ?>-value" class="text-end"><?= e('$' . number_format((float) $lot['value_at_lot_cost'], 2)) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </td>
</tr>
