<?php /** @var array $order  @var array $lines  @var array $supplier  @var string $client  @var array $company
 * The purchase order as the supplier reads it; rendered to PDF by purchase_order_pdf() (dompdf: tables, no flexbox). */
$money = static fn(float $v): string => '$' . number_format($v, 2);
$qty = static fn(mixed $v): string => rtrim(rtrim(number_format((float) $v, 4), '0'), '.');
$amount = static fn(array $l): float => round((float) $l['qty_ordered'] * (float) $l['unit_price'], 2);
$subtotal = array_sum(array_map($amount, $lines));
$shipping = (float) ($order['shipping_cost'] ?? 0);
$revision = (int) ($order['revision'] ?? 0);
$stamp = ['draft' => 'DRAFT — NOT YET APPROVED', 'cancelled' => 'CANCELLED'][$order['status']] ?? null;
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8" />
<title>Purchase order <?= e($order['number']) ?></title>
<style>
    @page { margin: 18mm 16mm 20mm 16mm; }
    body { font-family: 'DejaVu Sans', sans-serif; font-size: 9.5pt; color: #1f2933; }
    h1 { font-size: 20pt; margin: 0; letter-spacing: 1px; }
    table { width: 100%; border-collapse: collapse; }
    .head td { vertical-align: top; }
    .client { font-size: 14pt; font-weight: bold; }
    .muted { color: #6b7280; }
    .label { color: #6b7280; font-size: 8pt; text-transform: uppercase; letter-spacing: .5px; }
    .box { border: 1px solid #d5dae1; padding: 8px 10px; }
    .meta td { padding: 2px 0; }
    .meta td.k { color: #6b7280; padding-right: 12px; }
    .lines { margin-top: 16px; }
    .lines th { background: #eef1f5; text-align: left; font-size: 8pt; text-transform: uppercase; letter-spacing: .5px; padding: 6px 6px; border-bottom: 1px solid #c5ccd6; }
    .lines td { padding: 7px 6px; border-bottom: 1px solid #e3e7ec; vertical-align: top; }
    .lines tr { page-break-inside: avoid; }
    .num { text-align: right; white-space: nowrap; }
    .detail { color: #4b5563; font-size: 8.5pt; margin-top: 2px; }
    .totals { margin-top: 10px; }
    .totals td { padding: 3px 6px; }
    .totals .grand td { font-weight: bold; font-size: 11pt; border-top: 1px solid #1f2933; padding-top: 6px; }
    .stamp { border: 2px solid #b42318; color: #b42318; font-weight: bold; padding: 4px 10px; display: inline-block; margin-top: 6px; }
    .notes { margin-top: 16px; }
    .foot { position: fixed; bottom: -12mm; left: 0; right: 0; font-size: 8pt; color: #6b7280; text-align: center; }
</style>
</head>
<body>
<div class="foot"><?= e($client) ?> · Purchase order <?= e($order['number']) ?><?= $revision > 0 ? ' · Revision ' . e($revision) : '' ?></div>
<table class="head">
    <tr>
        <td style="width: 55%">
            <?php if (!empty($company['logo'])): ?><div style="margin-bottom: 6px"><img src="<?= e($company['logo']) ?>" alt="" style="max-height: 60px; max-width: 220px" /></div><?php endif; ?>
            <div class="client" id="po-doc-client"><?= e($client) ?></div>
            <?php if (($company['address'] ?? '') !== ''): ?><div id="po-doc-company-address"><?= nl2br(e($company['address'])) ?></div><?php endif; ?>
            <?php if (($company['phone'] ?? '') !== '' || ($company['email'] ?? '') !== ''): ?><div class="muted"><?= e(implode(' · ', array_filter([$company['phone'] ?? '', $company['email'] ?? '']))) ?></div><?php endif; ?>
        </td>
        <td style="width: 45%; text-align: right">
            <h1>PURCHASE ORDER</h1>
            <div style="font-size: 13pt; font-weight: bold; margin-top: 2px" id="po-doc-number"><?= e($order['number']) ?></div>
            <?php if ($revision > 0): ?><div id="po-doc-revision">Revision <?= e($revision) ?> — replaces earlier copies</div><?php endif; ?>
            <?php if ($stamp !== null): ?><div class="stamp" id="po-doc-stamp"><?= e($stamp) ?></div><?php endif; ?>
        </td>
    </tr>
</table>
<table class="head" style="margin-top: 16px">
    <tr>
        <td style="width: 55%; padding-right: 12px">
            <div class="box">
                <div class="label">Supplier</div>
                <div style="font-weight: bold; font-size: 11pt" id="po-doc-supplier"><?= e($order['supplier_name']) ?></div>
                <?php if (trim((string) ($supplier['address'] ?? '')) !== ''): ?><div><?= nl2br(e(trim((string) $supplier['address']))) ?></div><?php endif; ?>
                <?php if (trim((string) ($supplier['contact_name'] ?? '')) !== ''): ?><div>Attn: <?= e($supplier['contact_name']) ?></div><?php endif; ?>
                <?php if (trim((string) ($supplier['email'] ?? '')) !== '' || trim((string) ($supplier['phone'] ?? '')) !== ''): ?>
                <div class="muted"><?= e(implode(' · ', array_filter([trim((string) ($supplier['email'] ?? '')), trim((string) ($supplier['phone'] ?? ''))]))) ?></div>
                <?php endif; ?>
            </div>
        </td>
        <td style="width: 45%">
            <table class="meta">
                <tr><td class="k">Order date</td><td id="po-doc-ordered-on"><?= e(format_date($order['ordered_on']) ?: '—') ?></td></tr>
                <tr><td class="k">Expected</td><td id="po-doc-expected-on"><?= e(format_date($order['expected_on']) ?: '—') ?></td></tr>
                <tr><td class="k">Deliver to</td><td><?= e($order['premises_name'] ?? '') ?><?php if (($company['address'] ?? '') !== ''): ?><br /><?= nl2br(e($company['address'])) ?><?php endif; ?></td></tr>
                <tr><td class="k">Ordered by</td><td><?= e($order['created_by_name'] ?? '') ?></td></tr>
                <?php if (!empty($order['approved_by_name'])): ?><tr><td class="k">Approved by</td><td><?= e($order['approved_by_name']) ?>, <?= e(format_date($order['approved_at'])) ?></td></tr><?php endif; ?>
            </table>
        </td>
    </tr>
</table>
<table class="lines">
    <thead>
        <tr><th style="width: 4%">#</th><th style="width: 41%">Item</th><th class="num" style="width: 14%">Quantity</th><th class="num" style="width: 13%">Unit price</th><th class="num" style="width: 13%">Amount</th><th style="width: 15%">Expected</th></tr>
    </thead>
    <tbody>
    <?php foreach ($lines as $line): ?>
        <tr>
            <td><?= e($line['line_no']) ?></td>
            <td>
                <div style="font-weight: bold"><?= e($line['item_name']) ?></div>
                <div class="detail">Our item <?= e($line['item_code']) ?><?= !empty($line['supplier_sku']) ? ' · Your SKU ' . e($line['supplier_sku']) : '' ?></div>
                <?php if (!empty($line['item_details'])): ?><div class="detail"><?= nl2br(e($line['item_details'])) ?></div><?php endif; ?>
                <?php if (!empty($line['supplier_notes'])): ?><div class="detail"><strong>Note:</strong> <?= nl2br(e($line['supplier_notes'])) ?></div><?php endif; ?>
                <?php if ($line['status'] === 'cancelled' || $line['status'] === 'closed_short'): ?><div class="detail"><strong><?= e($line['status'] === 'cancelled' ? 'Cancelled' : 'Closed short') ?></strong></div><?php endif; ?>
            </td>
            <td class="num"><?= e($qty($line['qty_ordered'])) ?> <?= e($line['purchase_unit_code']) ?></td>
            <td class="num"><?= e(fmt_price($line['unit_price'])) ?></td>
            <td class="num"><?= e($money($amount($line))) ?></td>
            <td style="white-space: nowrap"><?= e(format_date($line['expected_on'] ?? $order['expected_on'])) ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>
<table class="totals">
    <tr><td style="width: 67%"></td><td class="muted" style="width: 20%">Lines</td><td class="num" style="width: 13%"><?= e($money($subtotal)) ?></td></tr>
    <tr><td></td><td class="muted">Shipping</td><td class="num" id="po-doc-shipping"><?= e($money($shipping)) ?></td></tr>
    <tr class="grand"><td style="border: 0"></td><td>Order total</td><td class="num" id="po-doc-total"><?= e($money($subtotal + $shipping)) ?></td></tr>
</table>
<?php if (trim((string) ($order['notes'] ?? '')) !== ''): ?>
<div class="notes"><div class="label">Notes</div><div><?= nl2br(e(trim((string) $order['notes']))) ?></div></div>
<?php endif; ?>
</body>
</html>
