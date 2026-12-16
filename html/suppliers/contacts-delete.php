<?php
declare(strict_types=1);
// POST /suppliers/{id}/contacts/delete (contact_id) — remove one contact (db/027). Answers the Contacts tab.
require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/features/suppliers/queries.php';

require_post();
verify_csrf();
$user = require_right('purchasing.write');

$id = request_integer('id') ?? not_found('That supplier does not exist.');
$pdo = db();
$supplier = find_supplier($pdo, $id) ?? not_found('That supplier does not exist.');
$contact = find_supplier_contact($pdo, $id, request_integer('contact_id') ?? 0) ?? not_found('That contact does not exist.');
$errors = [];
try {
    $pdo->beginTransaction();
    delete_supplier_contact($pdo, (int) $contact['id']);
    log_activity($pdo, 'supplier_contact_removed', 'supplier', $id, $supplier['name'], $contact, null, ['contact' => $contact['name']], 'supplier-view');
    $pdo->commit();
    hx_trigger('supplierChanged');
    emit_action_status(true, ['record_id' => $id, 'did' => 'Removed ' . $contact['name'] . ' from ' . $supplier['name']]);
} catch (PDOException $exception) {
    if ($pdo->inTransaction()) { $pdo->rollBack(); }
    error_log($exception->getMessage());
    $errors['form'] = db_error_message($exception) ?? 'The contact could not be removed.';
    http_response_code(422);
}
header('Vary: HX-Request');
echo view('suppliers/contacts-tab.php', [
    'supplier' => $supplier, 'contacts' => find_supplier_contacts($pdo, $id), 'contactInput' => [], 'contactErrors' => $errors, 'canEdit' => true,
]);
