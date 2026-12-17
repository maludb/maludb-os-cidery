<?php
declare(strict_types=1);

/**
 * Send suppliers and customers to the General Ledger (app/gl.php): each supplier becomes the ledger's vendor "supplier:<id>",
 * each customer its customer "customer:<id>". Safe to run again — the ledger changes what it already has and makes nothing twice.
 *   php scripts/gl-sync-parties.php            only the ones the ledger has not taken yet (never sent, or refused last time)
 *   php scripts/gl-sync-parties.php --all      every supplier and customer
 */
if (PHP_SAPI !== 'cli') { fwrite(STDERR, "CLI only.\n"); exit(1); }
require_once dirname(__DIR__) . '/app/bootstrap.php';

if (!gl_enabled()) { fwrite(STDERR, "No General Ledger is configured: set GL_API_URL and GL_API_TOKEN in config/.env.\n"); exit(1); }
$who = gl_call('GET', 'whoami');
if ($who === null || $who['status'] !== 200) { fwrite(STDERR, 'The General Ledger did not accept the token: ' . gl_error_message($who) . "\n"); exit(1); }
echo 'General Ledger: ' . ($who['body']['ledger']['name'] ?? '?') . ' as ' . ($who['body']['application'] ?? '?') . ' (' . implode(', ', $who['body']['rights'] ?? []) . ")\n";
$all = in_array('--all', $argv, true);
$pdo = db();
$failed = 0;
foreach (GL_PARTIES as $kind => $cfg) {
    $ids = $pdo->query('SELECT id FROM ' . $cfg['table'] . ($all ? '' : ' WHERE ' . $cfg['column'] . ' IS NULL OR gl_sync_error IS NOT NULL') . ' ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
    $sent = 0;
    foreach ($ids as $id) {
        if (gl_sync_party($pdo, $kind, (int) $id)) {
            $sent++;
            continue;
        }
        $failed++;
        $st = $pdo->prepare('SELECT name, gl_sync_error FROM ' . $cfg['table'] . ' WHERE id = :id');
        $st->execute(['id' => $id]);
        $row = $st->fetch();
        echo '  ' . $kind . ' ' . $id . ' (' . $row['name'] . '): ' . ($row['gl_sync_error'] ?? 'no answer') . "\n";
    }
    echo ucfirst($kind) . 's: ' . $sent . ' of ' . count($ids) . " sent\n";
}
exit($failed === 0 ? 0 : 2);
