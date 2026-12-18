<?php /** @var ?array $plan  @var array $juiceLots */
// What the plan says to pull, above the juice rows of the pitch form; re-rendered (html/batches/juice-required.php) when the recipe or production order changes.
if (($plan ?? null) === null) { return; }
$available = [];
foreach ($juiceLots as $lot) { $available[(int) $lot['item_id']] = ($available[(int) $lot['item_id']] ?? 0) + (float) $lot['available_l']; }
?>
<div class="alert alert-info mb-0" id="batch-form-juice-required-list" role="status">
    <div class="fw-semibold mb-1">Juice required by the <?= e($plan['source']) ?> for <?= e(fmt_qty($plan['volume_l'], 'L', 2)) ?></div>
    <?php if ($plan['rows'] === []): ?><div class="fs-12">The recipe lists no juice or intermediate lines.</div><?php endif; ?>
    <?php foreach ($plan['rows'] as $itemId => $row): $have = $available[$itemId] ?? 0.0; $short = $have + 1e-9 < (float) $row['required_l']; ?>
        <div class="fs-12" id="batch-form-juice-required-<?= e($itemId) ?>">
            <span class="fw-semibold"><?= e(fmt_qty($row['required_l'], 'L', 2)) ?></span> of <?= e($row['item_code']) ?> <?= e($row['item_name']) ?>
            <span class="<?= $short ? 'text-danger' : 'text-muted' ?>">· <?= e(fmt_qty($have, 'L', 2)) ?> in released lots<?= $short ? ', not enough' : '' ?></span>
        </div>
    <?php endforeach; ?>
</div>
