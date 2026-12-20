<?php
/** @var int|string $n  @var array $line  @var array $catalog  @var array $lineErrors */
$p = 'purchase-order-form-line-' . $n;
$lineErrors = $lineErrors ?? [];
$item = $catalog[(int) ($line['item_id'] ?? 0)] ?? null;
$field = static fn(string $name) => 'lines[' . $n . '][' . $name . ']';
$err = static fn(string $name) => isset($lineErrors[$name]) ? '<div class="invalid-feedback d-block">' . e($lineErrors[$name]) . '</div>' : '';
$inv = static fn(string $name) => isset($lineErrors[$name]) ? ' is-invalid' : '';
// On an approved order a stored line carries its id; one a receipt names keeps its item and cannot be removed (amend.php).
$lineId = (int) ($line['id'] ?? 0);
$locked = $lineId > 0 && !empty($line['on_receipt']);
?>
<div class="po-line border rounded p-3 mb-3" id="<?= e($p) ?>">
    <?php if ($lineId > 0): ?><input type="hidden" name="<?= e($field('id')) ?>" id="<?= e($p) ?>-id" value="<?= e($lineId) ?>" /><?php endif; ?>
    <div class="row g-3 align-items-end">
        <div class="col-12 col-md-4">
            <label class="fw-semibold fs-12" for="<?= e($p) ?>-item-id-open" id="<?= e($p) ?>-item-id-label">Item</label>
            <?php if ($locked): ?>
            <input type="hidden" name="<?= e($field('item_id')) ?>" value="<?= e($line['item_id']) ?>" />
            <div class="form-control bg-light" id="<?= e($p) ?>-item-locked"><?= e($item === null ? '' : $item['code'] . ' — ' . $item['name']) ?></div><?= $err('item_id') ?>
            <div class="fs-11 text-muted mt-1" id="<?= e($p) ?>-received"><?= e(fmt_qty($line['qty_received_base'] ?? 0, (string) ($line['base_unit_code'] ?? ($item['base_unit_code'] ?? '')))) ?> received — the item is fixed and the line stays.</div>
            <?php else: ?>
            <?= picker_field(['id' => $p . '-item-id', 'name' => $field('item_id'), 'source' => 'item', 'value' => $line['item_id'] ?? null, 'required' => true,
                'label' => $item === null ? null : $item['code'] . ' — ' . $item['name'], 'placeholder' => 'Choose an item', 'invalid' => isset($lineErrors['item_id']),
                'labelledby' => $p . '-item-id-label', 'include' => '#purchase-order-form-field-supplier-id',
                'extra' => ' hx-get="/purchase-orders/line-row" hx-trigger="change" hx-target="#' . e($p) . '" hx-swap="outerHTML"'
                    . ' hx-include="#' . e($p) . ', #purchase-order-form-field-supplier-id" hx-vals=\'{"n": "' . e($n) . '"}\'']) ?><?= $err('item_id') ?>
            <?php endif; ?>
        </div>
        <div class="col-6 col-md-2">
            <label class="fw-semibold fs-12" for="<?= e($p) ?>-qty-ordered">Quantity</label>
            <input type="number" step="any" min="0" class="form-control<?= $inv('qty_ordered') ?>" id="<?= e($p) ?>-qty-ordered" name="<?= e($field('qty_ordered')) ?>" value="<?= e($line['qty_ordered'] ?? '') ?>" /><?= $err('qty_ordered') ?>
        </div>
        <div class="col-6 col-md-2">
            <label class="fw-semibold fs-12" for="<?= e($p) ?>-purchase-unit-code">Unit</label>
            <select class="form-select<?= $inv('purchase_unit_code') ?>" id="<?= e($p) ?>-purchase-unit-code" name="<?= e($field('purchase_unit_code')) ?>">
                <?php foreach (($item['units'] ?? []) as $code => $unit): ?>
                    <option value="<?= e($code) ?>"<?= ($line['purchase_unit_code'] ?? '') === (string) $code ? ' selected' : '' ?>><?= e($unit['label']) ?></option>
                <?php endforeach; ?>
            </select><?= $err('purchase_unit_code') ?>
        </div>
        <div class="col-6 col-md-2">
            <label class="fw-semibold fs-12" for="<?= e($p) ?>-unit-price">Price per unit</label>
            <div class="input-group"><div class="input-group-text">$</div>
                <input type="number" step="any" min="0" class="form-control<?= $inv('unit_price') ?>" id="<?= e($p) ?>-unit-price" name="<?= e($field('unit_price')) ?>" value="<?= e($line['unit_price'] ?? '') ?>" /></div><?= $err('unit_price') ?>
        </div>
        <div class="col-6 col-md-2">
            <label class="fw-semibold fs-12" for="<?= e($p) ?>-expected-on">Expected</label>
            <input type="date" class="form-control<?= $inv('expected_on') ?>" id="<?= e($p) ?>-expected-on" name="<?= e($field('expected_on')) ?>" value="<?= e($line['expected_on'] ?? '') ?>" /><?= $err('expected_on') ?>
        </div>
    </div>
    <?php if (($item['details'] ?? null) !== null): ?>
    <div class="fs-12 text-muted mt-2" id="<?= e($p) ?>-item-details"><?= nl2br(e($item['details'])) ?></div>
    <?php endif; ?>
    <?php if (!empty($line['supplier_notes'])): ?>
    <div class="fs-12 text-muted mt-1" id="<?= e($p) ?>-supplier-notes"><span class="fw-semibold">Notes for this supplier:</span> <?= nl2br(e($line['supplier_notes'])) ?></div>
    <?php endif; ?>
    <?php if (!$locked): ?>
    <div class="text-end mt-2">
        <button type="button" class="btn btn-sm btn-light-brand" id="<?= e($p) ?>-remove-btn" hx-on:click="this.closest('.po-line').remove()"><i class="feather-trash-2 me-1"></i>Remove line</button>
    </div>
    <?php endif; ?>
</div>
