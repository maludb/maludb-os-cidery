<?php
declare(strict_types=1);
// POST /suppliers/{id}/contacts/save — add a contact, or with contact_id change that one (db/027). Answers the Contacts tab.
require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/features/suppliers/queries.php';

require_post();
verify_csrf();
$user = require_right('purchasing.write');

$id = request_integer('id') ?? not_found('That supplier does not exist.');
$pdo = db();
$supplier = find_supplier($pdo, $id) ?? not_found('That supplier does not exist.');
$contactId = request_integer('contact_id');
$before = null;
if ($contactId !== null) {
    $before = find_supplier_contact($pdo, $id, $contactId) ?? not_found('That contact does not exist.');
}
$input = [];
foreach (SUPPLIER_CONTACT_FIELDS as $field => $max) {
    $input[$field] = request_string($field, $max + 1);      // one over, so "too long" is said rather than cut
}
[$values, $errors] = supplier_contact_from_input($input);

if ($errors === []) {
    try {
        $pdo->beginTransaction();
        if ($before === null) {
            $row = insert_supplier_contact($pdo, $id, $values);
            log_activity($pdo, 'supplier_contact_added', 'supplier', $id, $supplier['name'], null, $row, ['contact' => $row['name']], 'supplier-view');
        } else {
            $row = update_supplier_contact($pdo, $contactId, $values);
            log_activity($pdo, 'supplier_contact_updated', 'supplier', $id, $supplier['name'], $before, $row, ['contact' => $row['name']], 'supplier-view');
        }
        $pdo->commit();
        hx_trigger('supplierChanged');
        emit_action_status(true, ['record_id' => $id, 'contact_id' => (int) $row['id'], 'did' => ($before === null ? 'Added ' : 'Updated ') . $row['name'] . ' at ' . $supplier['name']]);
        $input = [];
        $contactId = null;
    } catch (PDOException $exception) {
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
        error_log($exception->getMessage());
        $errors['form'] = db_error_message($exception) ?? 'The contact could not be saved.';
    }
}
if ($errors !== []) {
    http_response_code(422);
    emit_action_status(false, ['errors' => $errors]);
}
header('Vary: HX-Request');
echo view('suppliers/contacts-tab.php', [
    'supplier' => $supplier, 'contacts' => find_supplier_contacts($pdo, $id), 'contactInput' => $input + ($contactId !== null ? ['id' => $contactId] : []),
    'contactErrors' => $errors, 'canEdit' => true,
]);
