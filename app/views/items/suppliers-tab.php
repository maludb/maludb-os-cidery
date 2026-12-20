<?php /** @var array $item  @var array $suppliers  @var array $supplierInput  @var array $supplierErrors  @var array $unitOptions  @var bool $canEdit
 * The suppliers that sell an item (app.supplier_items; db/029 the dated quote) — the same rows as a supplier's Items tab, seen
 * from the item: a table, and — for purchasing — one form that links a supplier or, when $supplierInput carries an id,
 * changes that supplier's terms and quote. Rendered inside #item-view-pane-suppliers; suppliers-save and suppliers-edit
 * answer with this same fragment. */
require_once dirname(__DIR__, 2) . '/features/suppliers/item-terms.php';
$id = (int) $item['id'];
$base = $item['base_unit_code'];
$supplierInput = $supplierInput ?? [];
$supplierErrors = $supplierErrors ?? [];
$canEdit = $canEdit ?? false;
$p = 'item-suppliers-form';
$paneTarget = '#item-view-pane-suppliers';
$editingId = (int) ($supplierInput['id'] ?? 0);
$url = '/items/' . $id . '/suppliers/';
$editingName = '';
foreach ($suppliers as $row) { if ((int) $row['id'] === $editingId) { $editingName = $row['supplier_name']; } }
?>
<div class="mb-4"><h5 class="fw-bold mb-0 me-4"><span class="d-block mb-2">Suppliers</span><span class="fs-12 fw-normal text-muted text-truncate-1-line">Suppliers that sell this item, with purchase unit and dated quote. A supplier's purchase order offers the items linked to it.</span></h5></div>
<?= view('shared/validation-errors.php', ['errors' => $supplierErrors, 'id' => 'item-suppliers-form-errors']) ?>
<div class="table-responsive mb-4">
    <table class="table table-hover mb-0" id="item-view-suppliers-table">
        <thead class="thead-light">
            <tr>
                <th id="item-view-suppliers-col-supplier">Supplier</th>
                <th id="item-view-suppliers-col-supplier-sku">Supplier SKU</th>
                <th id="item-view-suppliers-col-purchase-unit">Purchase unit</th>
                <th id="item-view-suppliers-col-last-price">Quoted price</th>
                <th id="item-view-suppliers-col-quoted-on">Quoted on</th>
                <th id="item-view-suppliers-col-lead-time">Lead time</th>
                <th id="item-view-suppliers-col-actions" class="text-end">Actions</th>
            </tr>
        </thead>
        <tbody id="item-view-suppliers-tbody">
            <?php if ($suppliers === []): ?>
            <tr id="item-view-suppliers-empty"><td colspan="7" class="text-center text-muted py-4">No supplier sells this item yet.</td></tr>
            <?php endif; ?>
            <?php foreach ($suppliers as $row): $sid = (int) $row['id']; ?>
            <tr id="item-supplier-row-<?= e($sid) ?>"<?= $sid === $editingId ? ' class="table-active"' : '' ?>>
                <td id="item-supplier-row-<?= e($sid) ?>-supplier"><a <?= nav_attrs('/suppliers/' . (int) $row['supplier_id']) ?>><?= status_dot($row['active'] && $row['supplier_active'] ? 'success' : 'secondary') ?><span><?= e($row['supplier_name']) ?></span></a><?php if (!empty($row['po_notes'])): ?><div class="fs-12 text-muted" id="item-supplier-row-<?= e($sid) ?>-po-notes"><?= nl2br(e($row['po_notes'])) ?></div><?php endif; ?></td>
                <td id="item-supplier-row-<?= e($sid) ?>-supplier-sku"><?= e($row['supplier_sku']) ?></td>
                <td id="item-supplier-row-<?= e($sid) ?>-purchase-unit">1 <?= e($row['purchase_unit_code']) ?> = <?= e(items_plain_number($row['to_base_factor'])) ?> <?= e($base) ?></td>
                <td id="item-supplier-row-<?= e($sid) ?>-last-price"><?= $row['last_price'] === null ? '' : e(fmt_price($row['last_price']) . ' / ' . $row['purchase_unit_code']) ?></td>
                <td id="item-supplier-row-<?= e($sid) ?>-quoted-on"><?= e(format_date($row['quoted_on'])) ?></td>
                <td id="item-supplier-row-<?= e($sid) ?>-lead-time"><?= $row['lead_time_days'] === null ? '' : e($row['lead_time_days'] . ' days') ?></td>
                <td id="item-supplier-row-<?= e($sid) ?>-actions" class="text-end">
                    <?php if ($canEdit): ?>
                    <div class="hstack gap-2 justify-content-end">
                        <button type="button" id="item-supplier-row-<?= e($sid) ?>-edit-btn" class="avatar-text avatar-md border-0 bg-transparent" data-bs-toggle="tooltip" title="Edit"
                            hx-get="<?= e($url) ?>edit" hx-vals='<?= e(json_encode(['supplier_item_id' => $sid])) ?>' hx-target="<?= e($paneTarget) ?>" hx-swap="innerHTML" hx-push-url="false"><i class="feather-edit"></i></button>
                    </div>
                    <?php endif; ?>
                </td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php if ($canEdit): ?>
<form id="item-suppliers-form" method="post" action="<?= e($url) ?>save" hx-post="<?= e($url) ?>save" hx-target="<?= e($paneTarget) ?>" hx-swap="innerHTML">
    <?= csrf_field() ?>
    <?php if ($editingId > 0): ?><input type="hidden" name="supplier_item_id" id="item-suppliers-form-field-supplier-item-id" value="<?= e($editingId) ?>" /><?php endif; ?>
    <h6 class="fw-bold mb-4" id="item-suppliers-form-title"><?= $editingId > 0 ? 'Change a supplier\'s terms and quote' : 'Add a supplier' ?></h6>
    <?php if ($editingId > 0): ?>
        <?= form_static($p, 'supplier_id', 'Supplier', e($editingName)) ?>
    <?php else: ?>
        <?= form_picker($p, 'supplier_id', 'Supplier', 'supplier', $supplierInput['supplier_id'] ?? null, $supplierErrors, ['required' => true, 'placeholder' => 'Choose a supplier']) ?>
    <?php endif; ?>
    <?= form_input($p, 'supplier_sku', 'Supplier SKU', $supplierInput['supplier_sku'] ?? '', $supplierErrors, ['maxlength' => 60, 'icon' => 'feather-hash']) ?>
    <?= form_select($p, 'purchase_unit_code', 'Purchase unit', $unitOptions, $supplierInput['purchase_unit_code'] ?? $base, $supplierErrors, ['required' => true, 'blank' => 'Choose a unit']) ?>
    <?= form_input($p, 'to_base_factor', $base . ' per purchase unit', $supplierInput['to_base_factor'] ?? '', $supplierErrors, ['type' => 'number', 'min' => 0, 'step' => 'any', 'icon' => 'feather-repeat', 'help' => 'Leave blank to use the chosen unit\'s standard factor.']) ?>
    <?= form_input($p, 'last_price', 'Quoted price (per purchase unit)', $supplierInput['last_price'] ?? '', $supplierErrors, ['type' => 'number', 'min' => 0, 'step' => 'any', 'icon' => 'feather-dollar-sign', 'help' => 'Up to six decimals, for example 0.41082.']) ?>
    <?= form_input($p, 'quoted_on', 'Quote date', $supplierInput['quoted_on'] ?? '', $supplierErrors, ['type' => 'date', 'icon' => 'feather-calendar', 'help' => 'The date of the supplier\'s quote. Blank means today.']) ?>
    <?= form_input($p, 'lead_time_days', 'Lead time (days)', $supplierInput['lead_time_days'] ?? '', $supplierErrors, ['type' => 'number', 'min' => 0, 'step' => 1, 'icon' => 'feather-clock']) ?>
    <?= form_textarea($p, 'po_notes', 'Notes for this supplier', $supplierInput['po_notes'] ?? '', $supplierErrors, ['rows' => 2, 'help' => 'Printed on this supplier\'s purchase order lines for this item only, for example how it must be packed or shipped.']) ?>
    <?php if ($editingId > 0): ?>
        <?= form_checkbox($p, 'active', 'Active', (bool) ($supplierInput['active'] ?? true), ['help' => 'When inactive, this item is not offered on the supplier\'s purchase orders.']) ?>
    <?php endif; ?>
    <div class="hstack gap-2 justify-content-end">
        <?php if ($editingId > 0): ?>
        <button type="button" id="item-suppliers-form-cancel-btn" class="btn btn-light-brand" hx-get="<?= e($url) ?>edit" hx-target="<?= e($paneTarget) ?>" hx-swap="innerHTML" hx-push-url="false">Cancel</button>
        <?php endif; ?>
        <button type="submit" id="item-suppliers-form-save-btn" class="btn btn-primary"><i class="<?= $editingId > 0 ? 'feather-save' : 'feather-plus' ?> me-2"></i><span><?= $editingId > 0 ? 'Save supplier' : 'Add supplier' ?></span></button>
    </div>
</form>
<?php endif; ?>
