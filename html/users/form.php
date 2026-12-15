<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/features/users/queries.php';

$user = require_right('cidery.admin');
$id = request_integer('id');
if ($id !== null) {
    $target = find_user(db(), $id) ?? not_found('That user does not exist.');
    $screen = 'user-edit';
} else {
    $named = array_intersect(array_map('trim', explode(',', strtolower(request_string('role', 200)))), array_keys(role_catalogue()['roles']));
    $target = ['email' => request_string('email', 200), 'display_name' => '', 'roles' => $named !== [] ? array_values($named) : ['viewer']];
    $screen = 'user-add';
}
log_screen_entered($screen, 'user', $id, $target['display_name'] ?: null);
render_screen($id ? 'Edit User' : 'Invite User', $screen, (os_enabled() ? os_managed_notice() : '') . view('users/partials/form.php', ['target' => $target, 'roleChoices' => user_role_choices(db()), 'errors' => [], 'currentUserId' => (int) $user['id']]), 'user', $id);
