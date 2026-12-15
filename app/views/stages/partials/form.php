<?php /** @var array $stage  @var array $errors */
$id = $stage['id'] ?? null;
$isEdit = $id !== null;
$builtin = !empty($stage['is_builtin']);
$title = $isEdit ? 'Edit Stage' : 'Add Stage';
$p = 'stage-form';
?>
<?= view('shared/page-header.php', ['title' => $title, 'screen' => 'stage-form', 'crumbs' => ['Setup' => null, 'Stages' => '/stages/', $isEdit ? 'Edit' : 'Add' => null], 'actionsHtml' => form_actions('stage-form', '/stages/', 'Save Stage')]) ?>
<div class="main-content" id="stage-form-content">
    <form id="stage-form" method="post" action="/stages/save" hx-post="/stages/save" hx-target="#page-content" hx-swap="innerHTML">
        <?= csrf_field() ?>
        <?php if ($isEdit): ?><input type="hidden" name="id" value="<?= e($id) ?>" /><?php endif; ?>
        <div class="row"><div class="col-lg-12">
            <div class="card" id="stage-form-card">
                <div class="card-body">
                    <div class="mb-4"><h5 class="fw-bold mb-0 me-4"><span class="d-block mb-2">Stage</span><span class="fs-12 fw-normal text-muted text-truncate-1-line">The steps a batch goes through. A recipe chooses its stages from the active ones, in this order.</span></h5></div>
                    <?= view('shared/validation-errors.php', ['errors' => $errors, 'id' => 'stage-form-errors']) ?>
                    <?php if ($builtin): ?>
                        <div class="alert alert-info fs-12" id="stage-form-builtin-note"><i class="feather-info me-2"></i>Built-in stage: it cannot be deleted because the application relies on it. Rename it, reorder it, or make it inactive to hide it from recipes.</div>
                    <?php endif; ?>
                    <?= form_input($p, 'code', 'Code', $stage['code'] ?? '', $errors, ['required' => true, 'maxlength' => 30, 'icon' => 'feather-hash', 'autofocus' => !$isEdit, 'readonly' => $isEdit, 'help' => $isEdit ? 'The code cannot change once the stage exists.' : 'Lowercase letters, digits and underscores, for example juice_receipt. It cannot change later.']) ?>
                    <?= form_input($p, 'name', 'Name', $stage['name'] ?? '', $errors, ['required' => true, 'maxlength' => 80, 'icon' => 'feather-tag']) ?>
                    <?= form_input($p, 'display_order', 'Display order', $stage['display_order'] ?? 5, $errors, ['type' => 'number', 'min' => 0, 'step' => 1, 'required' => true, 'icon' => 'feather-list', 'help' => 'Lower numbers come first. The built-in stages start at 10, so a number below 10 makes a new first stage.']) ?>
                    <?= form_checkbox($p, 'active', 'Active', (bool) ($stage['active'] ?? true), ['last' => true, 'help' => 'An inactive stage is not offered when a recipe or a spec chooses a stage. Records that already use it keep it.']) ?>
                </div>
                <?php if ($isEdit && !$builtin): ?>
                    <div class="card-footer text-end" id="stage-form-footer">
                        <button type="button" class="btn btn-light-brand" id="stage-form-delete-btn" hx-post="/stages/<?= e($id) ?>/delete" hx-target="#page-content" hx-swap="innerHTML" hx-confirm="Delete stage <?= e($stage['name'] ?? $stage['code']) ?>? Only possible while nothing uses it."><i class="feather-trash-2 me-2"></i><span>Delete</span></button>
                    </div>
                <?php endif; ?>
            </div>
        </div></div>
    </form>
</div>
