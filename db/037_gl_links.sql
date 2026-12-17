-- 037: the General Ledger link on suppliers and customers.
--
-- Each supplier is a vendor in the General Ledger and each customer a customer there, made and kept in step through
-- the ledger's application API (app/gl.php; the ledger's docs/gl-application-api.md). The ledger knows our record as
-- "supplier:<id>" / "customer:<id>"; these columns are what it answered: its own id, when it last agreed, and the
-- sentence it gave when it did not (shown on the record with a button to send it again).
ALTER TABLE app.suppliers
    ADD COLUMN gl_vendor_id   bigint,
    ADD COLUMN gl_synced_at   timestamptz,
    ADD COLUMN gl_sync_error  text;
ALTER TABLE app.customers
    ADD COLUMN gl_customer_id bigint,
    ADD COLUMN gl_synced_at   timestamptz,
    ADD COLUMN gl_sync_error  text;
