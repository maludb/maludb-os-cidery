-- 027_supplier_contacts.sql — several contacts per supplier (2026-12-15; docs/21-supplier-contacts.md).
--
-- A supplier had one contact, kept on its own row (contact_name, email, phone). app.supplier_contacts holds any number:
-- name, office phone, mobile phone, email, address, notes. The supplier's own fields stay as they are (the Overview tab,
-- the list, the pickers and the records tools read them); every supplier that names a contact gets it as its first row
-- here, so the Contacts tab starts with what was already known.
CREATE TABLE IF NOT EXISTS app.supplier_contacts (
    id           bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    supplier_id  bigint NOT NULL REFERENCES app.suppliers (id) ON DELETE CASCADE,
    name         text   NOT NULL CHECK (btrim(name) <> '' AND length(name) <= 120),
    office_phone text   CHECK (office_phone IS NULL OR length(office_phone) <= 40),
    mobile_phone text   CHECK (mobile_phone IS NULL OR length(mobile_phone) <= 40),
    email        text   CHECK (email IS NULL OR length(email) <= 200),
    address      text   CHECK (address IS NULL OR length(address) <= 500),
    notes        text   CHECK (notes IS NULL OR length(notes) <= 2000),
    created_at   timestamptz NOT NULL DEFAULT now(),
    updated_at   timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS supplier_contacts_supplier ON app.supplier_contacts (supplier_id, lower(name));
DROP TRIGGER IF EXISTS supplier_contacts_touch ON app.supplier_contacts;
CREATE TRIGGER supplier_contacts_touch BEFORE UPDATE ON app.supplier_contacts FOR EACH ROW EXECUTE FUNCTION app.touch_updated_at();

INSERT INTO app.supplier_contacts (supplier_id, name, office_phone, email)
SELECT s.id, left(btrim(s.contact_name), 120), NULLIF(left(btrim(s.phone), 40), ''), NULLIF(left(btrim(s.email), 200), '')
  FROM app.suppliers s
 WHERE btrim(COALESCE(s.contact_name, '')) <> ''
   AND NOT EXISTS (SELECT 1 FROM app.supplier_contacts c WHERE c.supplier_id = s.id);
