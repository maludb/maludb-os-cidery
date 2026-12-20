-- 041_receipt_shipping.sql — an order's shipping goes into the cost of the lots received (2026-12-20).
--
-- The owner's decision: purchase_orders.shipping_cost (db/040) is part of what the goods cost. When a receipt
-- against an order is posted it takes a share of the order's shipping — in proportion to the value received, the
-- receipt that completes the order taking whatever is left — and spreads it over its lines by value. A line's
-- lot costs its purchase price plus its share; the receipt's journal and draft bill carry the same amounts.
--
--   goods_receipts.shipping_cost        the share of the order's shipping this receipt took, set at posting
--   goods_receipt_lines.shipping_cost   the line's part of it, inside its lot's unit cost
--
-- goods_receipt_lines.unit_cost_base stays the purchase price; the lot's unit_cost_base is the landed cost.
-- Safe to run again.

ALTER TABLE app.goods_receipts ADD COLUMN IF NOT EXISTS shipping_cost numeric(18,2) NOT NULL DEFAULT 0 CHECK (shipping_cost >= 0);
ALTER TABLE app.goods_receipt_lines ADD COLUMN IF NOT EXISTS shipping_cost numeric(18,2) NOT NULL DEFAULT 0 CHECK (shipping_cost >= 0);

COMMENT ON COLUMN app.goods_receipts.shipping_cost IS 'The share of the purchase order''s shipping this receipt took when posted; the sum of its lines'' shipping_cost.';
COMMENT ON COLUMN app.goods_receipt_lines.shipping_cost IS 'The line''s part of the receipt''s shipping, included in its lot''s unit cost (unit_cost_base here stays the purchase price).';
COMMENT ON COLUMN app.purchase_orders.shipping_cost IS 'The supplier''s shipping charge for the order; receipts take it into lot costs as the goods arrive (db/041).';
