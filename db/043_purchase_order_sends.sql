-- 043_purchase_order_sends.sql — a purchase order emailed to its supplier (2026-12-21).
--
-- The owner's request: a purchase order is a PDF that can be downloaded and emailed to the supplier
-- (app/features/purchase-orders/document.php). Each email sent is one row here, so the order says who it went to,
-- when, by whom and at which revision. Rows are never updated. Safe to run again.

CREATE TABLE IF NOT EXISTS app.purchase_order_sends (
    id                bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    purchase_order_id bigint NOT NULL REFERENCES app.purchase_orders(id) ON DELETE CASCADE,
    revision          integer NOT NULL,
    sent_to           text NOT NULL,
    cc                text,
    message           text,
    sent_by           bigint REFERENCES app.users(id),
    sent_at           timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX IF NOT EXISTS purchase_order_sends_po_idx ON app.purchase_order_sends (purchase_order_id, sent_at DESC);

COMMENT ON TABLE app.purchase_order_sends IS 'Each time a purchase order''s PDF was emailed to the supplier: to whom, by whom, when, and the order''s revision then.';
