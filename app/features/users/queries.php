<?php
declare(strict_types=1);

// Users admin. find_user, find_user_by_email, insert_user, update_user_profile, insert_one_time_token
// and expire_tokens_for_user live in features/auth/queries.php (always loaded).

// The roles a person may hold are the catalogue's (role_catalogue(), db/024): key => name, with a description each.
const USER_SORTS = ['display_name' => 'u.display_name', 'email' => 'lower(u.email)', 'role' => 'u.role', 'status' => 'u.status', 'last_login_at' => 'u.last_login_at'];
const USERS_LIST_COLUMNS = 'u.id, u.email, u.display_name, u.role, u.roles, u.status, u.last_login_at, u.totp_enabled_at, u.created_at';

function find_users(PDO $pdo, string $search = '', string $sort = 'display_name', int $page = 1): array
{
    $where = '';
    $params = [];
    if ($search !== '') {
        $where = ' WHERE u.display_name ILIKE :s OR u.email ILIKE :s';
        $params['s'] = '%' . $search . '%';
    }
    return paged_query(
        $pdo,
        'SELECT ' . USERS_LIST_COLUMNS . ' FROM app.users u' . $where . ' ORDER BY ' . order_by($sort, USER_SORTS, 'display_name'),
        'SELECT count(*) FROM app.users u' . $where,
        $params,
        $page
    );
}

/** Safe snapshot for the activity log: never includes password hash, TOTP secret or tokens. */
function users_log_snapshot(?array $user): ?array
{
    if ($user === null) {
        return null;
    }
    $snapshot = array_intersect_key($user, array_flip(['id', 'email', 'display_name', 'status']));
    $snapshot['roles'] = user_roles($user);
    return $snapshot;
}

/** key => ['name', 'description'] for the Users form, in the catalogue's order. */
function user_role_choices(PDO $pdo): array
{
    $choices = [];
    foreach ($pdo->query('SELECT role_key, name, description FROM app.app_roles ORDER BY sort_order, role_key') as $row) {
        $choices[$row['role_key']] = ['name' => $row['name'], 'description' => $row['description']];
    }
    return $choices;
}

function insert_invited_user(PDO $pdo, string $email, string $displayName, array $roles): array
{
    $created = insert_user($pdo, $email, $displayName, primary_role($roles), 'invited', null, false);
    return update_user_roles($pdo, (int) $created['id'], $roles);
}

/** The whole set a person holds; users.role follows as the first of them. */
function update_user_roles(PDO $pdo, int $id, array $roles): array
{
    $statement = $pdo->prepare('UPDATE app.users SET role = :role, roles = CAST(:roles AS text[]) WHERE id = :id RETURNING id, email, display_name, role, roles, status');
    $statement->execute(['role' => primary_role($roles), 'roles' => roles_literal($roles), 'id' => $id]);
    $row = $statement->fetch();
    if ($row === false) {
        throw new RuntimeException('User not found.');
    }
    return $row;
}

function update_user_status(PDO $pdo, int $id, string $status): array
{
    $statement = $pdo->prepare('UPDATE app.users SET status = :status WHERE id = :id RETURNING id, email, display_name, role, roles, status');
    $statement->execute(['status' => $status, 'id' => $id]);
    $row = $statement->fetch();
    if ($row === false) {
        throw new RuntimeException('User not found.');
    }
    return $row;
}

/** Active admins, row-locked so concurrent demotions cannot both pass the last-admin check. Call inside a transaction. */
function count_active_admins(PDO $pdo): int
{
    return count($pdo->query("SELECT id FROM app.users WHERE '" . ADMIN_ROLE . "' = ANY (roles) AND status = 'active' FOR UPDATE")->fetchAll());
}
