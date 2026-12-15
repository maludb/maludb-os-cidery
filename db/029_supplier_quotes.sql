-- 029_supplier_quotes.sql — a supplier's price for an item is a dated quote: supplier_items.last_price
-- (per purchase unit; the name is 004's) is what the supplier quoted and the new quoted_on is the day
-- of the quote. A quote such as 0.41082 each needs more than four decimals, so the quote and the
-- purchase order line's price carry six (the lot's unit_cost_base already does).
SET search_path = app, public;
BEGIN;

ALTER TABLE app.supplier_items
    ALTER COLUMN last_price TYPE numeric(18,6),
    ADD COLUMN IF NOT EXISTS quoted_on date;
COMMENT ON COLUMN app.supplier_items.last_price IS 'the supplier''s quoted price per purchase unit';
COMMENT ON COLUMN app.supplier_items.quoted_on IS 'the date of the quote in last_price';

ALTER TABLE app.purchase_order_lines ALTER COLUMN unit_price TYPE numeric(18,6);

COMMIT;
