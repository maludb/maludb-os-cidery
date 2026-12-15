<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/features/users/queries.php';

require_post();
os_refuse_if_managed();           // os-adoption: people are granted in the kernel
verify_csrf();
$user = require_right('cidery.admin');

$id = request_integer('id') ?? not_found('That user does not exist.');
$roles = request_roles();
$pdo = db();
$errors = [];
$target = find_user($pdo, $id) ?? not_found('That user does not exist.');
if ($roles === []) { $errors['roles'] = 'Choose at least one role.'; }

if ($errors === []) {
    try {
        $pdo->beginTransaction();
        $before = find_user($pdo, $id);
        if (in_array(ADMIN_ROLE, user_roles($before), true) && $before['status'] === 'active' && !in_array(ADMIN_ROLE, $roles, true) && count_active_admins($pdo) <= 1) {
            $pdo->rollBack();
            $errors['roles'] = 'The last active admin cannot lose the admin role. Make another user an admin first.';
        } else {
            $updated = update_user_roles($pdo, $id, $roles);
            log_activity($pdo, 'user_role_set', 'user', $id, $updated['display_name'], users_log_snapshot($before), users_log_snapshot($updated), [], 'user-edit');
            $pdo->commit();
            flash('success', 'Roles for "' . $updated['display_name'] . '" set to ' . implode('; ', array_map('role_label', $roles)) . '.');
            hx_trigger('userChanged');
            hx_location('/users/');
        }
    } catch (PDOException $exception) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        error_log($exception->getMessage());
        $errors['form'] = db_error_message($exception) ?? 'The roles could not be changed.';
    }
}
http_response_code(422);
render_screen('Edit User', 'user-edit', view('users/partials/form.php', ['target' => ['roles' => $roles] + $target, 'roleChoices' => user_role_choices($pdo), 'errors' => $errors, 'currentUserId' => (int) $user['id']]), 'user', $id);
