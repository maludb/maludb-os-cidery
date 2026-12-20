<?php
declare(strict_types=1);
// POST /purchase-orders/{id}/email — emails the order's PDF to the supplier and records it (document.php, db/043).
// An approved order only: a draft is not yet an order, and a cancelled one is not sent.
require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/mail.php';
require_once dirname(__DIR__, 2) . '/app/features/purchase-orders/document.php';

require_post();
verify_csrf();
$user = require_right('purchasing.write');
$pdo = db();
$id = request_integer('id') ?? not_found('That purchase order does not exist.');
$order = find_purchase_order($pdo, $id) ?? not_found('That purchase order does not exist.');
$to = trim(request_string('to', 200));
$cc = trim(request_string('cc', 200));
$message = request_string('message', 2000);
$error = null;
if (in_array($order['status'], ['draft', 'cancelled'], true)) { $error = 'A ' . $order['status'] . ' purchase order is not emailed. ' . ($order['status'] === 'draft' ? 'Approve it first.' : ''); }
elseif ($to === '' || filter_var($to, FILTER_VALIDATE_EMAIL) === false) { $error = 'Enter the email address to send the order to.'; }
elseif ($cc !== '' && filter_var($cc, FILTER_VALIDATE_EMAIL) === false) { $error = 'The copy address is not an email address.'; }
if ($error === null) {
    try {
        send_purchase_order($pdo, $order, $to, $cc !== '' ? $cc : null, $message, $user);
        log_activity($pdo, 'po_emailed', 'purchase_order', $id, $order['number'], null, null, ['to' => $to, 'cc' => $cc !== '' ? $cc : null, 'revision' => (int) $order['revision']], 'purchase-order-view');
        flash('success', 'Purchase order ' . $order['number'] . ' emailed to ' . $to . ($cc !== '' ? ', with a copy to ' . $cc : '') . '.');
    } catch (RuntimeException | PDOException $exception) {
        error_log('po email failed: ' . $exception->getMessage());
        log_activity($pdo, 'po_email_failed', 'purchase_order', $id, $order['number'], null, null, ['to' => $to, 'error' => mb_substr($exception->getMessage(), 0, 200)], 'purchase-order-view');
        $error = 'The order could not be emailed' . ($exception instanceof PDOException ? '.' : ': ' . $exception->getMessage());
    }
}
if ($error !== null) {
    flash('error', $error);
}
hx_location('/purchase-orders/' . $id);
