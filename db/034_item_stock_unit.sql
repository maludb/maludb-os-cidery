-- 034_item_stock_unit.sql — an item's stock shown in a unit of its own (2026-12-16).
--
-- On hand was shown in the client's display unit for the item's base unit (hL for every
-- liquid), so 20 L of flavoring read 0.2 hL. An item can now name the unit its stock is
-- shown in. Storage is unchanged: quantities stay in base units (L, kg, ea). NULL = the
-- client display unit, as before. Safe to run again.

ALTER TABLE app.items ADD COLUMN IF NOT EXISTS stock_unit_code text REFERENCES app.units(code);

COMMENT ON COLUMN app.items.stock_unit_code IS 'Unit the item''s stock is shown in on the On hand screens (same dimension as base_unit_code); NULL = the client display unit.';
