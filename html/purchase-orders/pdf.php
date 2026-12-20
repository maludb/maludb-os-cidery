<?php
declare(strict_types=1);
// GET /purchase-orders/{id}/pdf — the order as a PDF for the supplier (app/features/purchase-orders/document.php).
// ?inline=1 shows it in the browser instead of downloading it.
require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/features/purchase-orders/document.php';

$user = require_right('purchasing.read');
$pdo = db();
$id = request_integer('id') ?? not_found('That purchase order does not exist.');
$order = find_purchase_order($pdo, $id) ?? not_found('That purchase order does not exist.');
$pdf = purchase_order_pdf($pdo, $order);
log_activity($pdo, 'po_pdf_downloaded', 'purchase_order', $id, $order['number'], null, null, ['revision' => (int) $order['revision']], 'purchase-order-view');
header('Content-Type: application/pdf');
header('Content-Disposition: ' . (request_string('inline', 1) === '1' ? 'inline' : 'attachment') . '; filename="' . purchase_order_pdf_filename($order) . '"');
header('Content-Length: ' . strlen($pdf));
header('Cache-Control: private, no-store');
echo $pdf;
