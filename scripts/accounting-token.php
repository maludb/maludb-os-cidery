<?php
declare(strict_types=1);

/**
 * Tokens for the accounting outbox's API (app/accounting.php, docs/23-accounting-outbox.md) — what the connector reads
 * the events with.
 *   php scripts/accounting-token.php mint "Cidery accounting agent" [--expires YYYY-MM-DD]    prints the token ONCE
 *   php scripts/accounting-token.php list
 *   php scripts/accounting-token.php revoke <id>
 */
if (PHP_SAPI !== 'cli') { fwrite(STDERR, "CLI only.\n"); exit(1); }
require_once dirname(__DIR__) . '/app/bootstrap.php';

$pdo = db();
$command = $argv[1] ?? '';
if ($command === 'mint') {
    $label = trim((string) ($argv[2] ?? ''));
    if ($label === '' || str_starts_with($label, '--')) { fwrite(STDERR, "Give the token a label: php scripts/accounting-token.php mint \"Cidery accounting agent\"\n"); exit(1); }
    $expires = null;
    if (($at = array_search('--expires', $argv, true)) !== false) {
        $expires = (string) ($argv[$at + 1] ?? '');
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $expires)) { fwrite(STDERR, "--expires takes a date, YYYY-MM-DD.\n"); exit(1); }
    }
    $pdo->beginTransaction();
    $token = mint_accounting_token($pdo, mb_substr($label, 0, 80), null, $expires);
    log_activity($pdo, 'accounting_token_minted', 'accounting_token', $token['id'], $token['label'], null, ['label' => $token['label'], 'expires' => $expires], [], null, 'system', null, 'system');
    $pdo->commit();
    echo "Accounting token \"{$token['label']}\" (id {$token['id']}) — shown once:\n\n  {$token['raw']}\n\n  " . rtrim((string) config('app.base_url'), '/') . "/api/v1/accounting/\n";
    exit(0);
}
if ($command === 'list') {
    foreach ($pdo->query('SELECT id, label, token_hint, created_at, last_used_at, use_count, expires_at, revoked_at FROM app.accounting_tokens ORDER BY id') as $t) {
        printf("%3d  …%s  %-30s  used %d time(s)%s%s%s\n", $t['id'], $t['token_hint'], $t['label'], $t['use_count'],
            $t['last_used_at'] !== null ? ', last ' . substr((string) $t['last_used_at'], 0, 16) : '',
            $t['expires_at'] !== null ? ', expires ' . substr((string) $t['expires_at'], 0, 10) : '', $t['revoked_at'] !== null ? ', REVOKED' : '');
    }
    exit(0);
}
if ($command === 'revoke' && ctype_digit((string) ($argv[2] ?? ''))) {
    $pdo->beginTransaction();
    $statement = $pdo->prepare('UPDATE app.accounting_tokens SET revoked_at = now() WHERE id = :id AND revoked_at IS NULL RETURNING label');
    $statement->execute(['id' => (int) $argv[2]]);
    $label = $statement->fetchColumn();
    if ($label === false) { $pdo->rollBack(); fwrite(STDERR, "No live token {$argv[2]}.\n"); exit(1); }
    log_activity($pdo, 'accounting_token_revoked', 'accounting_token', (int) $argv[2], (string) $label, null, null, [], null, 'system', null, 'system');
    $pdo->commit();
    echo "Token {$argv[2]} (\"{$label}\") revoked.\n";
    exit(0);
}
fwrite(STDERR, "Usage: php scripts/accounting-token.php mint \"<label>\" [--expires YYYY-MM-DD] | list | revoke <id>\n");
exit(1);
