<?php /** @var array $supplier  @var array $items  @var array $itemInput  @var array $itemErrors  @var bool $canEdit  @var array $itemOptions  @var array $unitOptions
 * The items a supplier sells (app.supplier_items; db/029 the dated quote): a table, and — for purchasing — one form that adds
 * an item or, when $itemInput carries an id, changes that one's terms and quote. Rendered inside #supplier-view-pane-items;
 * items-save, items-edit and items-delete answer with this same fragment. A row can be removed until the item is on one of the
 * supplier's purchase orders. A purchase order for the supplier offers exactly the active rows. */
require_once dirname(__DIR__, 2) . '/features/suppliers/item-terms.php';
$id = (int) $supplier['id'];
$p = 'supplier-items-form';
$paneTarget = '#supplier-view-pane-items';
$editingId = (int) ($itemInput['id'] ?? 0);
$base = '/suppliers/' . $id . '/items/';
$onOrders = $canEdit ? supplier_item_order_counts(db(), $id) : [];
// The form is a modal (the owner's decision, 2026-12-16 — the third exemption to the no-modal rule, beside hx-confirm and
// the record picker): the Add an Item button opens it, Edit on a row opens it filled. It arrives already open
// (data-open) when a row is being changed or a save was refused and what was typed must be shown. The layout's
// form-modal script moves it to <body>, shows it, and clears it away before this pane is swapped again.
$formOpen = $editingId > 0 || $itemInput !== [];
?>
<div class="mb-4 d-flex align-items-start justify-content-between gap-3">
    <h5 class="fw-bold mb-0"><span class="d-block mb-2">Items</span><span class="fs-12 fw-normal text-muted">Items this supplier sells, with purchase unit and dated quote. A purchase order for this supplier offers these items.</span></h5>
    <?php if ($canEdit): ?>
    <button type="button" id="supplier-view-items-add-btn" class="btn btn-primary flex-shrink-0" data-form-modal-open="#supplier-items-modal"><i class="feather-plus me-2"></i><span>Add an Item</span></button>
    <?php endif; ?>
</div>
<?php if (!$formOpen): ?><?= view('shared/validation-errors.php', ['errors' => $itemErrors, 'id' => 'supplier-items-form-errors']) ?><?php endif; ?>
<div class="table-responsive mb-4">
    <table class="table table-hover mb-0" id="supplier-view-items-table">
        <thead class="thead-light">
            <tr>
                <th id="supplier-view-items-col-item">Item</th>
                <th id="supplier-view-items-col-supplier-sku">Supplier SKU</th>
                <th id="supplier-view-items-col-purchase-unit">Purchase unit</th>
                <th id="supplier-view-items-col-to-base-factor">Equivalent</th>
                <th id="supplier-view-items-col-last-price">Quoted price</th>
                <th id="supplier-view-items-col-quoted-on">Quoted on</th>
                <th id="supplier-view-items-col-lead-time">Lead time</th>
                <th id="supplier-view-items-col-active">Active</th>
                <th id="supplier-view-items-col-actions" class="text-end">Actions</th>
            </tr>
        </thead>
        <tbody id="supplier-view-items-tbody">
            <?php if ($items === []): ?>
            <tr id="supplier-view-items-empty"><td colspan="9" class="text-center text-muted py-4">This supplier has no items yet.</td></tr>
            <?php endif; ?>
            <?php foreach ($items as $row): $rid = (int) $row['id']; ?>
            <tr id="supplier-item-row-<?= e($rid) ?>"<?= $rid === $editingId ? ' class="table-active"' : '' ?>>
                <td id="supplier-item-row-<?= e($rid) ?>-item"><a <?= nav_attrs('/items/' . (int) $row['item_id']) ?>><?= status_dot($row['active'] ? 'success' : 'secondary') ?><span><?= e($row['item_code']) ?></span></a> <small class="text-muted"><?= e($row['item_name']) ?></small></td>
                <td id="supplier-item-row-<?= e($rid) ?>-supplier-sku"><?= e($row['supplier_sku']) ?></td>
                <td id="supplier-item-row-<?= e($rid) ?>-purchase-unit"><?= e($row['purchase_unit_code']) ?></td>
                <td id="supplier-item-row-<?= e($rid) ?>-to-base-factor">1 <?= e($row['purchase_unit_code']) ?> = <?= e(items_plain_number($row['to_base_factor'])) ?> <?= e($row['base_unit_code']) ?></td>
                <td id="supplier-item-row-<?= e($rid) ?>-last-price"><?= $row['last_price'] === null ? '' : e(fmt_price($row['last_price']) . ' / ' . $row['purchase_unit_code']) ?></td>
                <td id="supplier-item-row-<?= e($rid) ?>-quoted-on"><?= e(format_date($row['quoted_on'])) ?></td>
                <td id="supplier-item-row-<?= e($rid) ?>-lead-time"><?= $row['lead_time_days'] === null ? '' : e($row['lead_time_days'] . ' days') ?></td>
                <td id="supplier-item-row-<?= e($rid) ?>-active"><?= e(yes_no($row['active'])) ?></td>
                <td id="supplier-item-row-<?= e($rid) ?>-actions" class="text-end">
                    <?php if ($canEdit): ?>
                    <div class="hstack gap-2 justify-content-end">
                        <button type="button" id="supplier-item-row-<?= e($rid) ?>-edit-btn" class="avatar-text avatar-md border-0 bg-transparent" data-bs-toggle="tooltip" title="Edit"
                            hx-get="<?= e($base) ?>edit" hx-vals='<?= e(json_encode(['supplier_item_id' => $rid])) ?>' hx-target="<?= e($paneTarget) ?>" hx-swap="innerHTML" hx-push-url="false"><i class="feather-edit"></i></button>
                        <?php if (($onOrders[(int) $row['item_id']] ?? 0) === 0): ?>
                        <button type="button" id="supplier-item-row-<?= e($rid) ?>-delete-btn" class="avatar-text avatar-md border-0 bg-transparent" data-bs-toggle="tooltip" title="Remove"
                            hx-post="<?= e($base) ?>delete" hx-vals='<?= e(json_encode(['supplier_item_id' => $rid])) ?>' hx-target="<?= e($paneTarget) ?>" hx-swap="innerHTML"
                            hx-confirm="Remove <?= e($row['item_code']) ?> from the items this supplier sells?"><i class="feather-trash-2"></i></button>
                        <?php else: ?>
                        <span id="supplier-item-row-<?= e($rid) ?>-delete-locked" class="avatar-text avatar-md border-0 bg-transparent text-muted" data-bs-toggle="tooltip" title="On a purchase order — turn Active off instead of removing"><i class="feather-lock"></i></span>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                </td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php if ($canEdit): ?>
<div class="modal fade" id="supplier-items-modal" tabindex="-1" aria-labelledby="supplier-items-form-title" aria-hidden="true"
     data-form-modal="<?= e($paneTarget) ?>" data-open="<?= $formOpen ? '1' : '0' ?>" data-reset-url="<?= e($base) ?>edit">
    <div class="modal-dialog modal-lg modal-dialog-scrollable modal-fullscreen-md-down">
        <form class="modal-content" id="supplier-items-form" method="post" action="<?= e($base) ?>save" hx-post="<?= e($base) ?>save" hx-target="<?= e($paneTarget) ?>" hx-swap="innerHTML">
            <div class="modal-header">
                <h5 class="modal-title" id="supplier-items-form-title"><?= $editingId > 0 ? 'Change an item\'s terms and quote' : 'Add an item' ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close" id="supplier-items-form-close-btn"></button>
            </div>
            <div class="modal-body">
    <?= csrf_field() ?>
    <?php if ($editingId > 0): ?><input type="hidden" name="supplier_item_id" id="supplier-items-form-field-supplier-item-id" value="<?= e($editingId) ?>" /><?php endif; ?>
    <?php if ($formOpen): ?><?= view('shared/validation-errors.php', ['errors' => $itemErrors, 'id' => 'supplier-items-form-errors']) ?><?php endif; ?>
    <?php if ($editingId > 0): ?>
        <?= form_static($p, 'item_id', 'Item', e($itemOptions[(int) ($itemInput['item_id'] ?? 0)] ?? '')) ?>
    <?php else: ?>
        <?= form_select($p, 'item_id', 'Item', $itemOptions, $itemInput['item_id'] ?? '', $itemErrors, ['required' => true, 'blank' => 'Choose an item']) ?>
    <?php endif; ?>
    <?= form_input($p, 'supplier_sku', 'Supplier SKU', $itemInput['supplier_sku'] ?? '', $itemErrors, ['maxlength' => 60, 'icon' => 'feather-hash']) ?>
    <?= form_select($p, 'purchase_unit_code', 'Purchase unit', $unitOptions, $itemInput['purchase_unit_code'] ?? '', $itemErrors, ['required' => true, 'blank' => 'Choose a unit']) ?>
    <?= form_input($p, 'to_base_factor', 'Base units per purchase unit', $itemInput['to_base_factor'] ?? '', $itemErrors, ['type' => 'number', 'min' => 0, 'step' => 'any', 'icon' => 'feather-repeat', 'help' => 'Leave blank to use the chosen unit\'s standard factor.']) ?>
    <?= form_input($p, 'last_price', 'Quoted price (per purchase unit)', $itemInput['last_price'] ?? '', $itemErrors, ['type' => 'number', 'min' => 0, 'step' => 'any', 'icon' => 'feather-dollar-sign', 'help' => 'Up to six decimals, for example 0.41082.']) ?>
    <?= form_input($p, 'quoted_on', 'Quote date', $itemInput['quoted_on'] ?? '', $itemErrors, ['type' => 'date', 'icon' => 'feather-calendar', 'help' => 'The date of the supplier\'s quote. Blank means today.']) ?>
    <?= form_input($p, 'lead_time_days', 'Lead time (days)', $itemInput['lead_time_days'] ?? '', $itemErrors, ['type' => 'number', 'min' => 0, 'step' => 1, 'icon' => 'feather-clock']) ?>
    <?= form_textarea($p, 'po_notes', 'Notes for this supplier', $itemInput['po_notes'] ?? '', $itemErrors, ['rows' => 2, 'help' => 'Printed on this supplier\'s purchase order lines for this item only, for example how it must be packed or shipped.']) ?>
    <?php if ($editingId > 0): ?>
        <?= form_checkbox($p, 'active', 'Active', (bool) ($itemInput['active'] ?? true), ['help' => 'An inactive item is not offered on this supplier\'s purchase orders.']) ?>
    <?php endif; ?>
            </div>
            <div class="modal-footer">
                <button type="button" id="supplier-items-form-cancel-btn" class="btn btn-light-brand" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" id="supplier-items-form-save-btn" class="btn btn-primary"><i class="<?= $editingId > 0 ? 'feather-save' : 'feather-plus' ?> me-2"></i><span><?= $editingId > 0 ? 'Save item' : 'Add item' ?></span></button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>
