<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/features/stages/queries.php';

require_post();
verify_csrf();
$user = require_right('processing.write');

$pdo = db();
$id = request_integer('id');
$before = $id !== null ? (find_stage($pdo, $id) ?? not_found('That stage does not exist.')) : null;
$input = [
    'id' => $id,
    'is_builtin' => $before !== null && $before['is_builtin'],
    // A stage keeps its code once it exists: recipes, batches and readings refer to it.
    'code' => $before !== null ? $before['code'] : strtolower(trim(request_string('code', 30))),
    'name' => request_string('name', 80),
    'display_order' => request_string('display_order', 6),
    'active' => post_bool('active'),
];
$errors = [];
if ($input['code'] === '') { $errors['code'] = 'Code is required.'; }
elseif (!preg_match(STAGE_CODE_PATTERN, $input['code'])) { $errors['code'] = 'Start with a letter; use lowercase letters, digits and underscores, 2 to 30 characters.'; }
if ($input['name'] === '') { $errors['name'] = 'Name is required.'; }
if ($input['display_order'] === '' || !ctype_digit($input['display_order'])) { $errors['display_order'] = 'Display order must be a whole number, 0 or more.'; }
if ($before !== null && !$input['active'] && in_array($before['code'], STAGE_ALWAYS_ACTIVE, true)) { $errors['active'] = $before['name'] . ' is where a packaging run puts a batch and stays active.'; }

if ($errors === []) {
    try {
        $pdo->beginTransaction();
        $stage = $id === null ? insert_stage($pdo, $input['code'], $input['name'], (int) $input['display_order'], $input['active'])
            : update_stage($pdo, $id, $input['name'], (int) $input['display_order'], $input['active']);
        log_activity($pdo, $id === null ? 'stage_created' : 'stage_updated', 'stage', (int) $stage['id'], $stage['code'], $before, $stage, [], $id === null ? 'stage-add' : 'stage-edit');
        $pdo->commit();
        flash('success', 'Stage "' . $stage['name'] . '" saved.');
        hx_location('/stages/');
    } catch (PDOException $exception) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        error_log($exception->getMessage());
        if (is_unique_violation($exception)) {
            $errors['code'] = 'That code already exists.';
        } else {
            $errors['form'] = db_error_message($exception) ?? 'The stage could not be saved.';
        }
    }
}
http_response_code(422);
render_screen($id ? 'Edit Stage' : 'Add Stage', $id ? 'stage-edit' : 'stage-add', view('stages/partials/form.php', ['stage' => $input, 'errors' => $errors]), 'stage', $id);
