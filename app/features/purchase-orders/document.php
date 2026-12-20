<?php
declare(strict_types=1);
require_once __DIR__ . '/amend.php';
require_once __DIR__ . '/../suppliers/queries.php';
require_once __DIR__ . '/../settings/queries.php';

/**
 * The purchase order as a document for the supplier (2026-12-21): one HTML page rendered to PDF by dompdf, downloaded
 * from the order page (html/purchase-orders/pdf.php) or emailed to the supplier with the PDF attached
 * (html/purchase-orders/email.php; each email is a row in app.purchase_order_sends, db/043). It says what the order's
 * lines say — the item details and supplier notes copied onto them (db/040) — plus the supplier's own SKU, the
 * shipping and the total, and the revision when the order was changed after approval (db/042).
 */

/** Everything the document shows: order, lines (each with supplier_sku), supplier, contacts. */
function purchase_order_document_data(PDO $pdo, array $order): array
{
    $lines = find_purchase_order_lines($pdo, (int) $order['id']);
    $skus = $pdo->prepare('SELECT item_id, supplier_sku FROM app.supplier_items WHERE supplier_id = :s AND supplier_sku IS NOT NULL');
    $skus->execute(['s' => (int) $order['supplier_id']]);
    $skuByItem = $skus->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach ($lines as &$line) {
        $line['supplier_sku'] = $skuByItem[(int) $line['item_id']] ?? null;
    }
    unset($line);
    return ['order' => $order, 'lines' => $lines, 'supplier' => find_supplier($pdo, (int) $order['supplier_id']) ?? [],
            'client' => (string) (client_settings()['client_name'] ?? config('app.name')), 'company' => purchase_order_company($pdo)];
}

/** The company as the document's letterhead (Setup, Organization; db/044): address, phone, email, logo (a data: URI or null). */
function purchase_order_company(PDO $pdo): array
{
    $settings = client_settings();
    $logo = find_client_logo($pdo);
    return [
        'address' => trim((string) ($settings['address'] ?? '')), 'phone' => trim((string) ($settings['phone'] ?? '')), 'email' => trim((string) ($settings['email'] ?? '')),
        'logo' => $logo === null ? null : 'data:' . $logo[0] . ';base64,' . base64_encode($logo[1]),
    ];
}

/** "PO-00012.pdf", or "PO-00012-rev2.pdf" once the order has been changed after approval. */
function purchase_order_pdf_filename(array $order): string
{
    $name = preg_replace('/[^A-Za-z0-9_-]+/', '-', (string) $order['number']);
    return $name . ((int) ($order['revision'] ?? 0) > 0 ? '-rev' . (int) $order['revision'] : '') . '.pdf';
}

/** The document's HTML (app/views/purchase-orders/document.php). */
function purchase_order_document_html(PDO $pdo, array $order): string
{
    return view('purchase-orders/document.php', purchase_order_document_data($pdo, $order));
}

/** The document as PDF bytes. Letter, portrait; no remote fetches, no PHP in the page. */
function purchase_order_pdf(PDO $pdo, array $order): string
{
    $tmp = sys_get_temp_dir();
    $options = new Dompdf\Options();
    $options->set('isRemoteEnabled', false);
    $options->set('isPhpEnabled', false);
    $options->set('defaultFont', 'DejaVu Sans');
    $options->set('tempDir', $tmp);
    $options->set('fontCache', $tmp);
    $options->set('chroot', $tmp);
    $pdf = new Dompdf\Dompdf($options);
    $pdf->setPaper('letter', 'portrait');
    $pdf->loadHtml(purchase_order_document_html($pdo, $order), 'UTF-8');
    $pdf->render();
    $pdf->addInfo('Title', 'Purchase order ' . $order['number']);
    return (string) $pdf->output();
}

/** The addresses the order can be emailed to, most likely first: the supplier's own, then its contacts'. address => label. */
function purchase_order_recipients(PDO $pdo, int $supplierId): array
{
    $out = [];
    $supplier = find_supplier($pdo, $supplierId);
    if ($supplier !== null && trim((string) $supplier['email']) !== '') {
        $out[trim((string) $supplier['email'])] = $supplier['name'];
    }
    foreach (find_supplier_contacts($pdo, $supplierId) as $contact) {
        $email = trim((string) ($contact['email'] ?? ''));
        if ($email !== '' && !isset($out[$email])) {
            $out[$email] = $contact['name'];
        }
    }
    return $out;
}

/** Each time the order was emailed, newest first: sent_at, sent_to, cc, revision, message, sent_by_name. */
function find_purchase_order_sends(PDO $pdo, int $purchaseOrderId): array
{
    $statement = $pdo->prepare('SELECT s.sent_at, s.sent_to, s.cc, s.revision, s.message, u.display_name AS sent_by_name
        FROM app.purchase_order_sends s LEFT JOIN app.users u ON u.id = s.sent_by WHERE s.purchase_order_id = :id ORDER BY s.sent_at DESC, s.id DESC');
    $statement->execute(['id' => $purchaseOrderId]);
    return $statement->fetchAll();
}

/**
 * Email the order's PDF to the supplier (and to $cc, a copy, when given) through MaluMail and record it. Replies go to the sender. Without a MaluMail
 * key (development) the message is written to the error log and treated as sent, like send_mail().
 * Throws RuntimeException when the mail service refuses or cannot be reached; nothing is recorded then.
 */
function send_purchase_order(PDO $pdo, array $order, string $to, ?string $cc, string $message, array $sender): void
{
    $pdf = purchase_order_pdf($pdo, $order);
    $file = purchase_order_pdf_filename($order);
    $client = (string) (client_settings()['client_name'] ?? config('app.name'));
    $revision = (int) ($order['revision'] ?? 0);
    $subject = 'Purchase order ' . $order['number'] . ($revision > 0 ? ' (revision ' . $revision . ')' : '') . ' from ' . $client;
    $data = ['order' => $order, 'client' => $client, 'message' => $message, 'sender' => $sender, 'file' => $file];
    $mail = [
        'from' => config('malumail.from'), 'from_name' => $client, 'to' => $to, 'subject' => $subject,
        'html' => view('emails/purchase-order.html.php', $data), 'text' => view('emails/purchase-order.txt.php', $data),
        'attachments' => [['filename' => $file, 'content_type' => 'application/pdf', 'content_base64' => base64_encode($pdf)]],
    ];
    if (trim((string) ($sender['email'] ?? '')) !== '') { $mail['reply_to'] = trim((string) $sender['email']); }
    // The copy is a second message of its own: MaluMail's send takes one recipient.
    foreach (array_filter([$to, $cc]) as $address) {
        $mail['to'] = $address;
        if ((string) config('malumail.api_key') === '') {
            error_log('[mail:dev] to=' . $address . ' subject=' . $subject . ' attachment=' . $file . ' (' . strlen($pdf) . " bytes)\n" . $mail['text']);
            continue;
        }
        $result = malumail_send($mail);
        if (!empty($result['rejected'])) {
            throw new RuntimeException('The mail service would not send to ' . $address . '.');
        }
    }
    $pdo->prepare('INSERT INTO app.purchase_order_sends (purchase_order_id, revision, sent_to, cc, message, sent_by) VALUES (:po, :revision, :to, :cc, :message, :by)')
        ->execute(['po' => (int) $order['id'], 'revision' => $revision, 'to' => $to, 'cc' => $cc, 'message' => $message !== '' ? $message : null, 'by' => (int) $sender['id']]);
}
