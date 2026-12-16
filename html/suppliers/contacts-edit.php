<?php
declare(strict_types=1);
// GET /suppliers/{id}/contacts/edit?contact_id= — the Contacts tab with the form filled for one contact;
// with no contact_id, the tab with the empty form (what Cancel asks for). A fragment of the supplier screen, not a screen.
require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/features/suppliers/queries.php';

$user = require_right('purchasing.write');
$id = request_integer('id') ?? not_found('That supplier does not exist.');
$pdo = db();
$supplier = find_supplier($pdo, $id) ?? not_found('That supplier does not exist.');
$contactId = request_integer('contact_id');
$contact = $contactId === null ? [] : (find_supplier_contact($pdo, $id, $contactId) ?? not_found('That contact does not exist.'));
header('Vary: HX-Request');
echo view('suppliers/contacts-tab.php', [
    'supplier' => $supplier, 'contacts' => find_supplier_contacts($pdo, $id), 'contactInput' => $contact, 'contactErrors' => [], 'canEdit' => true,
]);
