<?php
declare(strict_types=1);

/**
 * The accounting outbox from the command line (app/accounting.php, docs/23-accounting-outbox.md).
 *   php scripts/accounting-outbox.php status       how many events stand where, and the ones that need a person
 *   php scripts/accounting-outbox.php backfill     journals and draft bills for the receipts, draft invoices for the shipments, posted before the outbox (safe to run again)
 */
if (PHP_SAPI !== 'cli') { fwrite(STDERR, "CLI only.\n"); exit(1); }
require_once dirname(__DIR__) . '/app/bootstrap.php';

$pdo = db();
$command = $argv[1] ?? 'status';
if ($command === 'backfill') {
    $written = accounting_backfill($pdo);
    echo "Receipts: {$written['goods_receipt']} journal event(s) and {$written['bill']} draft bill event(s) written. Shipments against orders: {$written['invoice']} draft invoice event(s) written.\n";
    $command = 'status';
}
if ($command !== 'status') { fwrite(STDERR, "Usage: php scripts/accounting-outbox.php status | backfill\n"); exit(1); }
$summary = accounting_outbox_summary($pdo);
printf("Outbox: %d event(s) — %d pending, %d delivered, %d failed, %d skipped.\n", $summary['total'], $summary['counts']['pending'], $summary['counts']['delivered'], $summary['counts']['failed'], $summary['counts']['skipped']);
foreach ($pdo->query("SELECT e.kind, e.source_type, count(*) AS n, sum(e.amount) AS amount FROM app.accounting_events e GROUP BY 1, 2 ORDER BY 1, 2") as $r) {
    printf("  %-8s %-14s %4d%s\n", $r['kind'], $r['source_type'], $r['n'], $r['amount'] !== null ? '   ' . $r['amount'] : '');
}
if ($summary['oldest_pending'] !== null) {
    echo "Oldest pending: {$summary['oldest_pending']['key']} since " . substr((string) $summary['oldest_pending']['created_at'], 0, 16) . ".\n";
}
foreach ($pdo->query("SELECT e.event_key, d.status, d.attempts, d.last_error FROM app.accounting_events e JOIN app.accounting_event_deliveries d ON d.event_id = e.id WHERE d.status = 'failed' OR (d.status = 'pending' AND d.last_error IS NOT NULL) ORDER BY e.id") as $r) {
    printf("  %s %s after %d attempt(s): %s\n", $r['event_key'], $r['status'], $r['attempts'], $r['last_error']);
}
exit($summary['counts']['failed'] > 0 ? 2 : 0);
