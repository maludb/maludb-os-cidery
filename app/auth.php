<?php
declare(strict_types=1);

require_once __DIR__ . '/features/auth/queries.php';

/** The role that holds every right (the catalogue's is_admin role; the kernel's super-admin holds it everywhere). */
const ADMIN_ROLE = 'admin';

/** The signed-in user for this request, or null. Cached per request. */
function current_user(): ?array
{
    static $user = false;
    if ($user !== false) {
        return $user;
    }
    $id = $_SESSION['user_id'] ?? null;
    if ($id === null) {
        // The assistant acting for a user (localhost only, see verify_action_token()) — or, under the Business OS,
        // the kernel's actions server relaying an agent's run token or a person's action token (app/os.php).
        $tokenUser = verify_action_token($_SERVER[ACTION_TOKEN_HEADER] ?? null);
        if ($tokenUser !== null) {
            $GLOBALS['__action_token_user'] = $tokenUser;
            $id = $tokenUser;
        }
    }
    if ($id === null) {
        return $user = null;
    }
    $found = find_user(db(), (int) $id);
    if ($found === null || $found['status'] !== 'active') {
        unset($_SESSION['user_id']);
        return $user = null;
    }
    // Under the OS a browser session lives only while the kernel says so: the user is linked and admitted and the
    // session is listed (a sign-out notice or a revocation ends it) — "if the kernel deactivated this person a minute
    // ago, is every door here already shut?" An action-token request is judged by the token instead.
    if (os_enabled() && !is_action_token_request()) {
        if (!os_user_admitted($found) || !os_session_is_listed(db(), session_id())) {
            unset($_SESSION['user_id']);
            return $user = null;
        }
    }
    return $user = $found;
}

function require_login(): array
{
    $user = current_user();
    if ($user === null && os_enabled()) {
        os_to_launcher();                                   // there is no login form while the kernel signs people in
    }
    if ($user === null) {
        $next = $_SERVER['REQUEST_URI'] ?? '/';
        $target = '/login' . ($next !== '/' && !str_starts_with($next, '/login') ? '?next=' . rawurlencode($next) : '');
        redirect($target);
    }
    return $user;
}

// ---- roles and rights (db/024_roles.sql; docs/20-user-roles.md) -----------------------------------------------------
// A role is (application, function): the application is this one, the function is the key ("purchasing"). A person
// holds a SET of roles (users.roles — standalone from the Users screen, under the OS from the kernel's grant). What a
// role gives is the catalogue's to say (app.app_role_rights); every gate asks for a RIGHT, never for a role's name.

/** The role keys this user holds. */
function user_roles(array $user): array
{
    $raw = trim((string) ($user['roles'] ?? ''), '{}');
    $held = $raw === '' ? [] : array_values(array_filter(array_map(static fn(string $r): string => trim($r, '" '), explode(',', $raw))));
    if ($held === [] && ($user['role'] ?? '') !== '') {
        $held = [(string) $user['role']];                   // a row written before db/024 backfilled the set
    }
    return $held;
}

/** The catalogue, read once per request: ['roles' => [key => name], 'rights' => [role key => [right keys]]]. */
function role_catalogue(): array
{
    static $catalogue = null;
    if ($catalogue === null) {
        $catalogue = ['roles' => [], 'rights' => []];
        foreach (db()->query('SELECT role_key, name FROM app.app_roles ORDER BY sort_order, role_key') as $row) {
            $catalogue['roles'][$row['role_key']] = $row['name'];
            $catalogue['rights'][$row['role_key']] = [];
        }
        foreach (db()->query('SELECT role_key, right_key FROM app.app_role_rights') as $row) {
            $catalogue['rights'][$row['role_key']][] = $row['right_key'];
        }
    }
    return $catalogue;
}

/** The application part of every role here ("cidery"). */
function role_application(): string
{
    return (string) config('os.app_key', 'cidery');
}

/** A role as people read it: "cidery, purchasing". */
function role_label(string $roleKey): string
{
    return role_application() . ', ' . $roleKey;
}

/** The one role users.role carries (lists, sorting): admin first, then the catalogue's order, viewer last. */
function primary_role(array $roles): string
{
    $order = array_keys(role_catalogue()['roles']);
    usort($order, static fn(string $a, string $b): int => [$a !== ADMIN_ROLE, $a === 'viewer'] <=> [$b !== ADMIN_ROLE, $b === 'viewer']);
    foreach ($order as $candidate) {
        if (in_array($candidate, $roles, true)) {
            return $candidate;
        }
    }
    return 'viewer';
}

/** A pg text[] literal of role keys (keys are [a-z0-9_], so no quoting is needed). */
function roles_literal(array $roles): string
{
    return '{' . implode(',', array_filter($roles, static fn($r): bool => is_string($r) && preg_match('/^[a-z][a-z0-9_]{0,39}$/', $r) === 1)) . '}';
}

/**
 * The roles a form or an action names: roles[] (checkboxes), or `roles` / `role` as one key or a comma list
 * ("purchasing, receiving" — "cidery, purchasing" reads the same). Only roles the catalogue offers, in its order.
 */
function request_roles(): array
{
    $raw = $_POST['roles'] ?? $_POST['role'] ?? [];
    $named = is_array($raw) ? $raw : preg_split('/[\s,;]+/', (string) $raw);
    $named = array_map(static fn($r): string => strtolower(trim((string) $r)), $named);
    return array_values(array_filter(array_keys(role_catalogue()['roles']), static fn(string $key): bool => in_array($key, $named, true)));
}

/** Every right this user's roles give. */
function user_rights(array $user): array
{
    static $cache = [];
    $key = (int) ($user['id'] ?? 0) . ':' . ($user['roles'] ?? '') . ':' . ($user['role'] ?? '');
    if (!isset($cache[$key])) {
        $rights = [];
        $catalogue = role_catalogue()['rights'];
        foreach (user_roles($user) as $role) {
            foreach ($catalogue[$role] ?? [] as $right) {
                $rights[$right] = true;
            }
        }
        $cache[$key] = $rights;
    }
    return array_keys($cache[$key]);
}

/** Does the user hold ANY of these rights? With none named: the admin right. */
function user_has_right(array $user, string ...$rights): bool
{
    $held = user_rights($user);
    if (in_array('cidery.admin', $held, true)) {
        return true;
    }
    return array_intersect($held, $rights) !== [];
}

/** The signed-in user, who must hold ANY of these rights (none named: the admin right) — else 403. */
function require_right(string ...$rights): array
{
    $user = require_login();
    if (user_has_right($user, ...$rights)) {
        return $user;
    }
    forbidden();
}

function normalize_email(string $email): string
{
    return strtolower(trim($email));
}

function hash_password(string $password): string
{
    return password_hash($password, PASSWORD_BCRYPT, ['cost' => 12]);
}

/** Returns an error message or null when the password is acceptable. */
function password_problem(string $password): ?string
{
    $min = (int) config('security.password_min_length', 12);
    if (mb_strlen($password) < $min) {
        return "Use at least {$min} characters.";
    }
    if (strlen($password) > 72) {
        return 'Use at most 72 bytes.';
    }
    return null;
}

/**
 * Establish the session after any successful primary authentication.
 * Returns the path to continue to: the 2FA challenge when enabled, else $next.
 */
function begin_session_for(array $user, string $method, string $next = '/'): string
{
    $pdo = db();
    if ($user['totp_enabled_at'] !== null) {
        session_regenerate_id(true);
        $_SESSION['pending_2fa_user_id'] = (int) $user['id'];
        $_SESSION['pending_2fa_method']  = $method;
        $_SESSION['pending_2fa_until']   = time() + 60 * (int) config('security.pending_2fa_minutes', 10);
        $_SESSION['pending_2fa_next']    = $next;
        unset($_SESSION['user_id']);
        log_activity($pdo, 'login_2fa_pending', 'user', (int) $user['id'], $user['display_name'], null, null, ['method' => $method], 'login',
            'screen', (int) $user['id'], 'user/' . $user['id'] . ' ' . $user['display_name']);
        return '/login/2fa';
    }
    complete_login($user, $method);
    return $next;
}

function complete_login(array $user, string $method): void
{
    session_regenerate_id(true);
    $_SESSION['user_id'] = (int) $user['id'];
    unset($_SESSION['pending_2fa_user_id'], $_SESSION['pending_2fa_method'], $_SESSION['pending_2fa_until'], $_SESSION['pending_2fa_next']);
    rotate_csrf_token();
    $pdo = db();
    if (os_enabled() && ($user['os_member_id'] ?? null) !== null) {
        os_session_open($pdo, (int) $user['os_member_id'], session_id());   // listed before anything asks current_user()
    }
    touch_last_login($pdo, (int) $user['id']);
    log_activity($pdo, $method === 'totp' || $method === 'recovery' ? 'login_2fa' : ($method === 'google' ? 'login_google' : 'login'),
        'user', (int) $user['id'], $user['display_name'], null, null, ['method' => $method], 'login',
        'screen', (int) $user['id'], 'user/' . $user['id'] . ' ' . $user['display_name']);
}

function logout_user(): void
{
    $user = current_user();
    if ($user !== null) {
        log_activity(db(), 'logout', 'user', (int) $user['id'], $user['display_name'], null, null, [], 'logout');
        if (os_enabled()) {
            os_end_session(db(), session_id(), 'member');
        }
    }
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
    }
    session_destroy();
}

/** Safe "next" path: same-origin absolute path only. */
function safe_next(?string $next): string
{
    if ($next === null || $next === '' || !str_starts_with($next, '/') || str_starts_with($next, '//') || str_contains($next, "\n")) {
        return '/';
    }
    return $next;
}

function generate_token(): string
{
    return bin2hex(random_bytes(32));
}

function token_hash(string $token): string
{
    return hash('sha256', $token);
}

function throttle_config(): array
{
    return [
        (int) config('security.lockout_attempts_per_email', 5),
        (int) config('security.lockout_attempts_per_ip', 20),
        (int) config('security.lockout_window_minutes', 15),
    ];
}

// Assistant action tokens ------------------------------------------------------------
// The assistant service performs actions by calling the app's own endpoints, as the
// user who spoke, through the localhost-only actions MCP server. PHP mints a short-lived
// HMAC token per command-bar message; the endpoints accept it in place of the session
// (and in place of CSRF, which protects cookie sessions) only from localhost.
// Format: base64url("{user_id}.{expires_unix}.{nonce}") . "." . base64url(hmac_sha256(payload, key))

const ACTION_TOKEN_HEADER = 'HTTP_X_ACTION_TOKEN';

function base64url_encode(string $bytes): string
{
    return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
}

function base64url_decode(string $text): string|false
{
    return base64_decode(strtr($text, '-_', '+/') . str_repeat('=', (4 - strlen($text) % 4) % 4), true);
}

function action_token_key(): string
{
    $key = (string) config('security.action_token_key');
    if (strlen($key) < 32) {
        throw new RuntimeException('security.action_token_key is not configured.');
    }
    return $key;
}

/** A token that lets the assistant act as $userId for $ttlSeconds. */
function mint_action_token(int $userId, int $ttlSeconds = 300): string
{
    $payload = base64url_encode($userId . '.' . (time() + $ttlSeconds) . '.' . bin2hex(random_bytes(8)));
    return $payload . '.' . base64url_encode(hash_hmac('sha256', $payload, action_token_key(), true));
}

/**
 * The user id a valid token carries, or null. Only accepted from localhost. Two families share the key:
 * Cidery's own 2-part token (its standalone assistant), and under the Business OS the tenant's 3-part (a person)
 * or 4-part (an agent run, relayed by the kernel's actions server) tokens — os_action_token_user().
 */
function verify_action_token(?string $token): ?int
{
    static $cache = [];
    $remote = $_SERVER['REMOTE_ADDR'] ?? '';
    if ($token === null || $token === '' || !in_array($remote, ['127.0.0.1', '::1'], true)) {
        return null;
    }
    if (array_key_exists($token, $cache)) {
        return $cache[$token];
    }
    $parts = explode('.', $token);
    if (count($parts) === 3 || count($parts) === 4) {
        $cache[$token] = null;                 // re-entrancy: a log row written while deciding must not ask again
        return $cache[$token] = os_enabled() ? os_action_token_user($token) : null;
    }
    if (count($parts) !== 2) {
        return null;
    }
    [$payload, $signature] = $parts;
    $expected = base64url_encode(hash_hmac('sha256', $payload, action_token_key(), true));
    if (!hash_equals($expected, $signature)) {
        return null;
    }
    $decoded = base64url_decode($payload);
    if ($decoded === false || !preg_match('/^(\d+)\.(\d+)\.[a-f0-9]{16}$/', $decoded, $m) || (int) $m[2] < time()) {
        return null;
    }
    return $cache[$token] = (int) $m[1];
}

/**
 * The kernel's token at a handler → the local user it acts as. A person's token names a member the users table
 * must already know and admit (never created here). An AGENT's run token: the first time a run token arrives for
 * a member with no user row, the kernel's run-facts call vouches for it (valid, an agent, endpoints of THIS
 * application) and a user row of kind agent is made, so activity rows have an actor; anything the kernel does not
 * vouch for is refused. Fail closed on an unreachable kernel.
 */
function os_action_token_user(string $token): ?int
{
    $isReplay = isset($_SERVER['HTTP_X_APPROVAL_REPLAY']);
    $signed = os_verify_relayed_token($token, (string) ($_SERVER['HTTP_X_ACTION_RELAY'] ?? ''), $isReplay);
    if ($signed === null) {
        return null;
    }
    [$memberId, $runId] = $signed;
    $pdo = db();
    $user = os_user_for_member($pdo, $memberId);
    if ($user === null && $runId !== null) {
        $facts = run_facts($token);
        $GLOBALS['__run_facts'] = $facts;
        if ($facts !== null && !empty($facts['valid']) && !empty($facts['is_agent']) && (int) ($facts['member_id'] ?? 0) === $memberId && !empty($facts['endpoints'])) {
            $name = trim((string) ($facts['member_name'] ?? '')) ?: ('Agent #' . $memberId);
            $capability = in_array($facts['capability'] ?? null, ['read', 'write', 'admin'], true) ? (string) $facts['capability'] : 'write';
            [$role, $osRoles] = os_roles_from_kernel(is_array($facts['roles'] ?? null) ? $facts['roles'] : [], $capability, 'user', null);
            $pdo->beginTransaction();
            try {
                $user = insert_user($pdo, 'agent-' . $memberId . '@os.invalid', $name, $role, 'active', null, true);
                $pdo->prepare("UPDATE app.users SET os_member_id = :m, os_member_kind = 'agent', roles = CAST(:rs AS text[]), os_roles = CAST(:rs AS text[]), os_capability = :c, os_synced_at = now() WHERE id = :id")
                    ->execute(['m' => $memberId, 'rs' => '{' . implode(',', $osRoles) . '}', 'c' => $capability, 'id' => (int) $user['id']]);
                log_activity($pdo, 'agent_admitted', 'user', (int) $user['id'], $name, null, ['os_member_id' => $memberId, 'roles' => $osRoles], ['run_id' => $runId], null, 'agent', (int) $user['id'], 'agent/' . $memberId . ' ' . $name);
                $pdo->commit();
            } catch (Throwable $e) {
                $pdo->rollBack();
                error_log('agent admission failed: ' . $e->getMessage());
                return null;
            }
            $user = find_user($pdo, (int) $user['id']);
        }
    }
    if (!os_user_admitted($user)) {
        log_activity($pdo, 'os_token_refused', 'user', null, null, null, null, ['member_id' => $memberId, 'reason' => 'unknown or inactive member'], null, 'agent', null, 'os/member:' . $memberId);
        return null;
    }
    $GLOBALS['__agent_run_id'] = $runId;
    $GLOBALS['__os_action_token'] = $token;
    if ($runId !== null && isset($_SERVER['HTTP_X_REQUEST_ID']) && preg_match('/^[A-Za-z0-9._:-]{4,80}$/', (string) $_SERVER['HTTP_X_REQUEST_ID'])) {
        $GLOBALS['__request_id'] = (string) $_SERVER['HTTP_X_REQUEST_ID'];   // the run's request id joins the kernel's ledger
    }
    header_remove('Set-Cookie');                                            // one request, no session
    return (int) $user['id'];
}

/** The kernel's agent run this request belongs to, when an agent acted through a run token. */
function current_agent_run_id(): ?int
{
    return $GLOBALS['__agent_run_id'] ?? null;
}

/** True when this request is the assistant acting through a valid action token. */
function is_action_token_request(): bool
{
    return ($GLOBALS['__action_token_user'] ?? null) !== null;
}
