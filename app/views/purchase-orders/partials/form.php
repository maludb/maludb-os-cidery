<?php /** @var array $order  @var array $lines  @var array $errors  @var array $lineErrors  @var array $catalog  @var array $suppliers  @var array $premises */
$id = $order['id'] ?? null;
$isEdit = $id !== null;
$title = $isEdit ? 'Edit ' . ($order['number'] ?? 'Purchase Order') : 'Add Purchase Order';
$cancelUrl = $isEdit ? '/purchase-orders/' . $id : '/purchase-orders/';
$p = 'purchase-order-form';
// Two ways to save: as a draft, or approved in the same step (open for receiving at once). The approving button
// carries approve=1 as the submitter; html/purchase-orders/save.php reads it.
$amending = $isEdit && in_array($order['status'] ?? 'draft', ['open', 'partial'], true);
$actions = '<a id="purchase-order-form-cancel-btn" class="btn btn-light-brand" ' . nav_attrs($cancelUrl) . '><i class="feather-x me-2"></i><span>Cancel</span></a>'
    . '<button type="submit" form="purchase-order-form" id="purchase-order-form-save-btn" class="btn btn-light-brand"><i class="feather-save me-2"></i><span>Save as Draft</span></button>'
    . '<button type="submit" form="purchase-order-form" name="approve" value="1" id="purchase-order-form-approve-btn" class="btn btn-primary"><i class="feather-check-circle me-2"></i><span>Save and Approve</span></button>';
if ($amending) {   // an approved order: one way to save, and the change is logged
    $actions = '<a id="purchase-order-form-cancel-btn" class="btn btn-light-brand" ' . nav_attrs($cancelUrl) . '><i class="feather-x me-2"></i><span>Cancel</span></a>'
        . '<button type="submit" form="purchase-order-form" id="purchase-order-form-save-changes-btn" class="btn btn-primary"><i class="feather-save me-2"></i><span>Save Changes</span></button>';
}
?>
<?= view('shared/page-header.php', ['title' => $title, 'screen' => 'purchase-order-form', 'crumbs' => ['Purchasing' => null, 'Purchase Orders' => '/purchase-orders/', $isEdit ? 'Edit' : 'Add' => null], 'actionsHtml' => $actions]) ?>
<div class="main-content" id="purchase-order-form-content">
    <form id="purchase-order-form" method="post" action="/purchase-orders/save" hx-post="/purchase-orders/save" hx-target="#page-content" hx-swap="innerHTML">
        <?= csrf_field() ?>
        <?php if ($isEdit): ?><input type="hidden" name="id" value="<?= e($id) ?>" /><?php endif; ?>
        <div class="row"><div class="col-lg-12">
            <div class="card" id="purchase-order-form-header-card">
                <div class="card-body">
                    <div class="mb-4"><h5 class="fw-bold mb-0 me-4"><span class="d-block mb-2">Order</span><span class="fs-12 fw-normal text-muted"><?= $amending ? 'This order is approved. It stays approved; every change saved here is written to its change log.' : 'Draft orders can change; approving opens the order for receiving.' ?></span></h5></div>
                    <?= view('shared/validation-errors.php', ['errors' => array_values($errors), 'id' => 'purchase-order-form-errors']) ?>
                    <?php if ($amending): ?>
                    <input type="hidden" name="supplier_id" id="<?= e(field_id($p, 'supplier_id')) ?>" value="<?= e($order['supplier_id']) ?>" />
                    <input type="hidden" name="premises_id" value="<?= e($order['premises_id']) ?>" />
                    <?= form_static($p, 'supplier_name', 'Supplier', e($order['supplier_name'] ?? '')) ?>
                    <?= form_static($p, 'premises_name', 'Premises', e($order['premises_name'] ?? '')) ?>
                    <?php else: ?>
                    <?= view('purchase-orders/partials/supplier-block.php', ['selected' => $order['supplier_id'] ?? '', 'errors' => $errors]) ?>
                    <?= form_select($p, 'premises_id', 'Premises', $premises, $order['premises_id'] ?? '', $errors, ['required' => true, 'blank' => count($premises) === 1 ? null : 'Choose a premises']) ?>
                    <?php endif; ?>
                    <?= form_input($p, 'ordered_on', 'Ordered on', $order['ordered_on'] ?? today(), $errors, ['type' => 'date', 'icon' => 'feather-calendar']) ?>
                    <?= form_input($p, 'expected_on', 'Expected on', $order['expected_on'] ?? '', $errors, ['type' => 'date', 'icon' => 'feather-calendar']) ?>
                    <?= form_input($p, 'shipping_cost', 'Shipping cost', is_numeric($order['shipping_cost'] ?? null) ? ((float) $order['shipping_cost'] > 0 ? number_format((float) $order['shipping_cost'], 2, '.', '') : '') : ($order['shipping_cost'] ?? ''), $errors, ['type' => 'number', 'min' => 0, 'step' => '0.01', 'icon' => 'feather-truck', 'help' => 'What the supplier charges to ship this order. It is added to the cost of the lots as they are received, in proportion to their value. Leave blank when shipping is included in the prices.']) ?>
                    <?= form_textarea($p, 'notes', 'Notes', $order['notes'] ?? '', $errors, ['last' => !$amending]) ?>
                    <?php if ($amending): ?><?= form_textarea($p, 'reason', 'Reason for the change', $order['reason'] ?? '', $errors, ['rows' => 2, 'last' => true, 'help' => 'Kept in the change log with what was changed, who changed it and when.']) ?><?php endif; ?>
                </div>
            </div>
            <div class="card" id="purchase-order-form-lines-card">
                <div class="card-header">
                    <h5 class="card-title">Lines</h5>
                    <button type="button" class="btn btn-sm btn-light-brand" id="purchase-order-form-add-line-btn"
                            hx-get="/purchase-orders/line-row" hx-target="#purchase-order-form-lines" hx-swap="beforeend"
                            hx-include="#purchase-order-form-field-supplier-id" hx-vals='js:{n: "n" + Date.now()}'><i class="feather-plus me-1"></i>Add line</button>
                </div>
                <div class="card-body" id="purchase-order-form-lines">
                    <?php foreach ($lines as $n => $line): ?>
                        <?= view('purchase-orders/partials/form-line.php', ['n' => $n, 'line' => $line, 'catalog' => $catalog, 'lineErrors' => $lineErrors[$n] ?? []]) ?>
                    <?php endforeach; ?>
                </div>
            </div>
        </div></div>
    </form>
</div>
