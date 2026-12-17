<?php /** @var array $version  @var array $lines  @var float $scaleL  @var float $scaleDisplay */
$scaleLabel = rtrim(rtrim(number_format((float) to_display($scaleL, 'L'), 3), '0'), '.') . ' ' . display_unit('L');
?>
<div id="recipe-view-lines-table">
    <div class="table-responsive">
        <table class="table table-hover mb-0" id="recipe-view-lines">
            <thead class="thead-light"><tr><th>#</th><th>Item</th><th>Stage</th><th>Purpose</th><th>Recipe quantity</th><th>At <?= e(fmt_qty($version['target_batch_volume_l'], 'L', 1)) ?></th><th id="recipe-view-scaled-heading">At <?= e($scaleLabel) ?></th><th>Mode</th><th class="text-end">Target price</th><th class="text-end" id="recipe-view-est-cost-heading">Est. cost at <?= e($scaleLabel) ?></th></tr></thead>
            <tbody>
            <?php foreach ($lines as $line): $lid = (int) $line['id']; $kind = recipe_unit_kind($line['item_class']); ?>
                <tr id="recipe-line-view-row-<?= e($lid) ?>">
                    <td><?= e($line['seq']) ?></td>
                    <td id="recipe-line-view-row-<?= e($lid) ?>-item"><?= e($line['item_code']) ?> <small class="text-muted"><?= e($line['item_name']) ?></small></td>
                    <td id="recipe-line-view-row-<?= e($lid) ?>-stage"><?= e($line['stage_name']) ?></td>
                    <td id="recipe-line-view-row-<?= e($lid) ?>-purpose"><?= e(RECIPE_PURPOSES[$line['purpose']] ?? $line['purpose']) ?></td>
                    <td id="recipe-line-view-row-<?= e($lid) ?>-qty"><?= e(recipe_line_qty_text($line)) ?> <?= $line['scales'] ? '' : '<small class="text-muted">fixed</small>' ?></td>
                    <td id="recipe-line-view-row-<?= e($lid) ?>-at-target"><?= fmt_qty_html($line['qty_at_target'], $line['base_unit_code'], 3, $kind) ?></td>
                    <td id="recipe-line-view-row-<?= e($lid) ?>-scaled" class="fw-semibold"><?= fmt_qty_html($line['qty_scaled'], $line['base_unit_code'], 3, $kind) ?></td>
                    <td id="recipe-line-view-row-<?= e($lid) ?>-mode"><?= e(RECIPE_MODES[$line['consumption_mode']] ?? $line['consumption_mode']) ?></td>
                    <td id="recipe-line-view-row-<?= e($lid) ?>-target-price" class="text-end"><?= ($line['est_price'] ?? null) === null ? '<span class="text-muted">None</span>' : e('$' . rtrim(rtrim(number_format((float) $line['est_price'], 6), '0'), '.') . ' / ' . $line['est_price_unit']) ?></td>
                    <td id="recipe-line-view-row-<?= e($lid) ?>-est-cost" class="text-end fw-semibold"><?= ($line['est_cost_scaled'] ?? null) === null ? '' : e('$' . number_format((float) $line['est_cost_scaled'], 2)) ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if ($lines === []): ?><tr id="recipe-view-lines-empty"><td colspan="10" class="text-center text-muted py-4">No lines yet.</td></tr><?php endif; ?>
            </tbody>
            <?php if ($lines !== []): $est = recipe_cost_estimate_totals($lines); $scaleDisplayQty = (float) to_display($scaleL, 'L'); ?>
            <tfoot>
                <tr id="recipe-view-est-total-row">
                    <td colspan="9" class="text-end"><span class="fw-semibold">Estimated materials cost</span><?php if ($est['missing'] > 0): ?> <small class="text-warning" id="recipe-view-est-missing"><?= e($est['missing']) ?> <?= $est['missing'] === 1 ? 'line has' : 'lines have' ?> no target price and <?= $est['missing'] === 1 ? 'is' : 'are' ?> not counted</small><?php endif; ?></td>
                    <td class="text-end fw-bold" id="recipe-view-est-total"><?= $est['priced'] === 0 ? '<span class="text-muted">—</span>' : e('$' . number_format($est['scaled'], 2)) ?><?php if ($est['priced'] > 0 && $scaleDisplayQty > 0): ?><div class="fs-12 fw-normal text-muted" id="recipe-view-est-per-unit"><?= e('$' . number_format($est['scaled'] / $scaleDisplayQty, 4) . ' / ' . display_unit('L')) ?></div><?php endif; ?></td>
                </tr>
            </tfoot>
            <?php endif; ?>
        </table>
    </div>
</div>
