<?php /** @var array $stage  @var bool $canEdit */ $id = (int) $stage['id']; $editUrl = '/stages/' . $id . '/edit'; $r = 'stage-row-' . $id; ?>
<tr id="<?= e($r) ?>">
    <td id="<?= e($r) ?>-order"><?= e($stage['display_order']) ?></td>
    <td id="<?= e($r) ?>-code"><a <?= $canEdit ? nav_attrs($editUrl) : 'href="javascript:void(0);"' ?>><?= status_dot($stage['active'] ? 'success' : 'secondary') ?><span><?= e($stage['code']) ?></span></a></td>
    <td id="<?= e($r) ?>-name"><?= e($stage['name']) ?></td>
    <td id="<?= e($r) ?>-recipes"><?= e($stage['recipe_count']) ?></td>
    <td id="<?= e($r) ?>-batches"><?= e($stage['batch_count']) ?></td>
    <td id="<?= e($r) ?>-active"><?= e(yes_no($stage['active'])) ?></td>
    <td id="<?= e($r) ?>-origin"><?= $stage['is_builtin'] ? badge('Built in', 'secondary') : badge('Custom', 'success') ?></td>
    <td id="<?= e($r) ?>-actions" class="text-end">
        <div class="hstack gap-2 justify-content-end">
            <?php if ($canEdit): ?><?= row_edit_button($r . '-edit-btn', $editUrl) ?><?php endif; ?>
        </div>
    </td>
</tr>
