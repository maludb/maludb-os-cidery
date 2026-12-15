<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/features/stages/queries.php';

$user = require_right('processing.write');
$id = request_integer('id');
if ($id !== null) {
    $stage = find_stage(db(), $id) ?? not_found('That stage does not exist.');
    $screen = 'stage-edit';
} else {
    $stage = ['display_order' => 5, 'active' => true, 'is_builtin' => false];
    $screen = 'stage-add';
}
log_screen_entered($screen, 'stage', $id, $stage['code'] ?? null);
render_screen($id ? 'Edit Stage' : 'Add Stage', $screen, view('stages/partials/form.php', ['stage' => $stage, 'errors' => []]), 'stage', $id);
