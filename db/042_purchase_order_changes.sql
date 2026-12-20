-- 042_purchase_order_changes.sql — an approved purchase order can be changed, and says how (2026-12-21).
--
-- The owner's request: an order must stay editable after it is approved — a quantity, a price, a date, the
-- shipping, a line added or dropped — with a record of every change. An open or partly received order is now
-- changed in place (its lines keep their ids, so receipts stay attached), and each save that changes something
-- is one revision:
--
--   purchase_orders.revision      0 as approved; +1 for each change after approval
--   purchase_order_changes        one row a revision: who, when, why, and what changed —
--                                 changes = [{"what": "Line 2 (8003) quantity", "from": "1,000 ea", "to": "1,200 ea"}, ...]
--
-- Drafts are not logged here: a draft is not yet an order. Rows are never updated or deleted. Safe to run again.

ALTER TABLE app.purchase_orders ADD COLUMN IF NOT EXISTS revision integer NOT NULL DEFAULT 0;

CREATE TABLE IF NOT EXISTS app.purchase_order_changes (
    id                bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    purchase_order_id bigint NOT NULL REFERENCES app.purchase_orders(id) ON DELETE CASCADE,
    revision          integer NOT NULL CHECK (revision > 0),
    changed_by        bigint REFERENCES app.users(id),
    changed_at        timestamptz NOT NULL DEFAULT now(),
    reason            text,
    changes           jsonb NOT NULL CHECK (jsonb_typeof(changes) = 'array' AND jsonb_array_length(changes) > 0),
    UNIQUE (purchase_order_id, revision)
);

CREATE OR REPLACE FUNCTION app.purchase_order_changes_immutable() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    RAISE EXCEPTION 'A purchase order''s change log is not edited.';
END $$;

DROP TRIGGER IF EXISTS purchase_order_changes_immutable ON app.purchase_order_changes;
CREATE TRIGGER purchase_order_changes_immutable BEFORE UPDATE ON app.purchase_order_changes
    FOR EACH ROW EXECUTE FUNCTION app.purchase_order_changes_immutable();

COMMENT ON TABLE app.purchase_order_changes IS 'The change log of approved purchase orders: one row for each save that changed an open or partly received order.';
COMMENT ON COLUMN app.purchase_orders.revision IS '0 as approved; +1 for each change after approval (app.purchase_order_changes).';
