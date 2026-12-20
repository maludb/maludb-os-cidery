-- 040_item_details_po_shipping.sql — an item's purchasing details, and shipping on a purchase order (2026-12-20).
--
-- The owner's request: a purchase order must say exactly what is being bought — for cans,
-- the liner (epoxy or BPA-NI), the end size (202 or another), the manufacturer — and that
-- must be set up once on the item, not typed on every order. An order also carries what
-- the supplier charges to ship it.
--
--   items.purchase_description                       the item described for a supplier, whoever sells it
--   items.manufacturer, items.manufacturer_part_no   who makes the item, and their number for it
--   item_details                                     the item's named details, free-form: "Liner" = "BPA-NI"
--   supplier_items.po_notes                          notes for one supplier about one item ("ship on
--                                                    half-height pallets"), on that supplier's orders only
--   purchase_order_lines.item_details,               the item's description and details, and the supplier's
--   purchase_order_lines.supplier_notes              notes, as they stood when the order was last saved — the
--                                                    order keeps saying what was ordered after either changes
--   purchase_orders.shipping_cost                    the supplier's shipping charge for the whole order
--
-- Shipping is recorded on the order here; db/041 takes it into lot costs as the goods are received.
-- Safe to run again.

ALTER TABLE app.items ADD COLUMN IF NOT EXISTS purchase_description text;
ALTER TABLE app.items ADD COLUMN IF NOT EXISTS manufacturer text;
ALTER TABLE app.items ADD COLUMN IF NOT EXISTS manufacturer_part_no text;

CREATE TABLE IF NOT EXISTS app.item_details (
    id       bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    item_id  bigint NOT NULL REFERENCES app.items(id) ON DELETE CASCADE,
    position integer NOT NULL,
    name     text NOT NULL CHECK (btrim(name) <> ''),
    value    text NOT NULL CHECK (btrim(value) <> '')
);
CREATE UNIQUE INDEX IF NOT EXISTS item_details_item_name_key ON app.item_details (item_id, lower(name));

ALTER TABLE app.supplier_items ADD COLUMN IF NOT EXISTS po_notes text;

ALTER TABLE app.purchase_order_lines ADD COLUMN IF NOT EXISTS item_details text;
ALTER TABLE app.purchase_order_lines ADD COLUMN IF NOT EXISTS supplier_notes text;
ALTER TABLE app.purchase_orders ADD COLUMN IF NOT EXISTS shipping_cost numeric(18,2) NOT NULL DEFAULT 0 CHECK (shipping_cost >= 0);

COMMENT ON COLUMN app.items.purchase_description IS 'The item described for a supplier; on every purchase order line for the item, whoever the supplier is.';
COMMENT ON COLUMN app.supplier_items.po_notes IS 'Notes for this supplier about this item; on this supplier''s purchase order lines for the item.';
COMMENT ON COLUMN app.purchase_order_lines.supplier_notes IS 'supplier_items.po_notes for the order''s supplier and the line''s item, copied when the order was last saved.';
COMMENT ON COLUMN app.items.manufacturer IS 'Who makes the item (not necessarily who sells it).';
COMMENT ON COLUMN app.items.manufacturer_part_no IS 'The manufacturer''s own number for the item.';
COMMENT ON TABLE app.item_details IS 'An item''s named purchasing details, for example Liner = BPA-NI; shown on every purchase order line for the item.';
COMMENT ON COLUMN app.purchase_order_lines.item_details IS 'The item''s purchase description (first line) and its manufacturer and details as text, copied when the order was last saved.';
COMMENT ON COLUMN app.purchase_orders.shipping_cost IS 'The supplier''s shipping charge for the order; recorded only, not in lot costs or accounting events.';
