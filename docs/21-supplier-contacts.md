# Supplier contacts

*Built 2026-12-15. Schema: `db/027_supplier_contacts.sql`. Proof: `scripts/prove-supplier-contacts.sh` (19 checks).*

A supplier can have any number of contacts. Each holds a **name** (required), **office phone**, **mobile phone**,
**email**, **address** and **notes**. They live in `app.supplier_contacts` and are shown on the supplier screen
(`/suppliers/{id}`) under a **Contacts** tab, after Overview.

- **Seeing them** needs `purchasing.read` (the supplier screen's own right). Phones and emails are links.
- **Adding, changing and removing** need `purchasing.write`. The Add a Contact button opens the form in a modal
  (since 2026-12-16, the owner's decision; before that it sat under the table); a row's Edit button opens the same
  modal filled; Remove asks first. No separate page — the three handlers answer the tab itself (`html/suppliers/contacts-save.php`, `contacts-edit.php`, `contacts-delete.php`).
- Logged against the supplier: `supplier_contact_added`, `supplier_contact_updated`, `supplier_contact_removed`,
  with the row before and after.
- Actions for the assistant: `supplier_contact_add`, `supplier_contact_update`, `supplier_contact_remove`
  (`docs/05-action-manifest.md`; both registries rebuilt).
- Deleting a supplier deletes its contacts.

**The supplier's own single contact stays.** `suppliers.contact_name`, `email` and `phone` are still what the
Overview tab, the supplier list, the record picker and the records tools show, and are still edited on the
supplier form. The migration copied each supplier's existing contact into the new table as its first row (phone
as office phone); after that the two are independent — changing one does not change the other. Owed if wanted:
marking one contact as the primary and retiring the three columns; a records tool that lists contacts.
