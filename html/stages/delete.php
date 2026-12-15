<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/features/stages/queries.php';

require_post();
verify_csrf();
$user = require_right('processing.write');
$pdo = db();
$id = request_integer('id') ?? not_found('That stage does not exist.');
$stage = find_stage($pdo, $id) ?? not_found('That stage does not exist.');
if ($stage['is_builtin']) {
    flash('error', '"' . $stage['name'] . '" is a built-in stage and cannot be deleted. Make it inactive instead.');
    hx_location('/stages/' . $id . '/edit');
}
try {
    $pdo->beginTransaction();
    $deleted = delete_stage($pdo, $id);
    if ($deleted) {
        log_activity($pdo, 'stage_deleted', 'stage', $id, $stage['code'], $stage, null, [], 'stage-edit');
    }
    $pdo->commit();
    flash($deleted ? 'success' : 'error', $deleted ? 'Stage "' . $stage['name'] . '" deleted.' : 'The stage could not be deleted.');
    hx_location($deleted ? '/stages/' : '/stages/' . $id . '/edit');
} catch (PDOException $exception) {
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
    error_log($exception->getMessage());
    flash('error', '"' . $stage['name'] . '" is used by a recipe, a batch or a reading, so it cannot be deleted. Make it inactive instead.');
}
hx_location('/stages/' . $id . '/edit');
