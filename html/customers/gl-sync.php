<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/features/customers/queries.php';

// Send this customer to the General Ledger again: the button a customer's page shows when the ledger did not take it.
require_post();
verify_csrf();
$user = require_right('sales.write', 'compliance.write');
$pdo = db();
$id = request_integer('id') ?? not_found('That customer does not exist.');
$customer = find_customer($pdo, $id) ?? not_found('That customer does not exist.');
if (!gl_enabled()) {
    flash('error', 'No General Ledger is connected.');
} elseif (gl_sync_party($pdo, 'customer', $id)) {
    $after = find_customer($pdo, $id);
    log_activity($pdo, 'customer_sent_to_ledger', 'customer', $id, $customer['name'], null, ['gl_customer_id' => $after['gl_customer_id']], [], 'customer-view');
    flash('success', '"' . $customer['name'] . '" is customer ' . $after['gl_customer_id'] . ' in the General Ledger.');
} else {
    flash('error', 'The General Ledger did not take it: ' . (find_customer($pdo, $id)['gl_sync_error'] ?? 'no answer'));
}
hx_location('/customers/' . $id);
