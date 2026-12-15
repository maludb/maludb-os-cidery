<?php /** @var string $prefix  @var array $roleChoices  @var array $held  @var array $errors
 * The roles a person holds, as checkboxes: each is (application, function) — "cidery, purchasing" — with what it gives. */
$id = field_id($prefix, 'roles'); ?>
<div class="row mb-0" id="<?= e($id) ?>-row">
    <div class="col-lg-4"><label id="<?= e($id) ?>-label" class="fw-semibold">Roles:</label></div>
    <div class="col-lg-8" id="<?= e($id) ?>">
        <?php foreach ($roleChoices as $key => $choice): $boxId = $id . '-' . str_replace('_', '-', $key); ?>
            <div class="form-check mb-2" id="<?= e($boxId) ?>-row">
                <input class="form-check-input<?= isset($errors['roles']) ? ' is-invalid' : '' ?>" type="checkbox" name="roles[]" value="<?= e($key) ?>" id="<?= e($boxId) ?>"<?= in_array($key, $held, true) ? ' checked' : '' ?> />
                <label class="form-check-label" for="<?= e($boxId) ?>"><span class="fw-semibold"><?= e(role_label($key)) ?></span> <span class="fs-12 text-muted">— <?= e($choice['description']) ?></span></label>
            </div>
        <?php endforeach; ?>
        <?php if (isset($errors['roles'])): ?><div class="fs-12 text-danger" id="<?= e($id) ?>-error"><?= e($errors['roles']) ?></div><?php endif; ?>
        <div class="fs-11 text-muted mt-1">A person may hold several. Each role lets them see and change its own function; Viewer sees everything and changes nothing; Admin does everything.</div>
    </div>
</div>
