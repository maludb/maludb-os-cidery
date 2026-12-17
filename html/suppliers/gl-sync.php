<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/features/suppliers/queries.php';

// Send this supplier to the General Ledger again (its vendor there): the button a supplier's page shows when the ledger did not take it.
require_post();
verify_csrf();
$user = require_right('purchasing.write');
$pdo = db();
$id = request_integer('id') ?? not_found('That supplier does not exist.');
$supplier = find_supplier($pdo, $id) ?? not_found('That supplier does not exist.');
if (!gl_enabled()) {
    flash('error', 'No General Ledger is connected.');
} elseif (gl_sync_party($pdo, 'supplier', $id)) {
    $after = find_supplier($pdo, $id);
    log_activity($pdo, 'supplier_sent_to_ledger', 'supplier', $id, $supplier['name'], null, ['gl_vendor_id' => $after['gl_vendor_id']], [], 'supplier-view');
    flash('success', '"' . $supplier['name'] . '" is vendor ' . $after['gl_vendor_id'] . ' in the General Ledger.');
} else {
    flash('error', 'The General Ledger did not take it: ' . (find_supplier($pdo, $id)['gl_sync_error'] ?? 'no answer') );
}
hx_location('/suppliers/' . $id);
