-- Recipe quantities in the unit the cidermaker measures in.
--
-- A recipe line was entered and shown in the client's display unit for the item's base
-- unit (hL for every liquid), so 600 mL of flavor read 0.006 hL. Each line now carries the
-- unit it was entered in, and an item names the unit its recipe lines start in. Storage is
-- unchanged: qty_per_batch_base and qty_per_l stay in base units. A NULL unit falls back
-- to the item's recipe unit, then to the display unit.
--
-- Adding a nullable column fires no row trigger, so recipe_lines_guard does not object.
-- Safe to run again.

ALTER TABLE app.items        ADD COLUMN IF NOT EXISTS recipe_unit_code text REFERENCES app.units(code);
ALTER TABLE app.recipe_lines ADD COLUMN IF NOT EXISTS unit_code        text REFERENCES app.units(code);

COMMENT ON COLUMN app.items.recipe_unit_code IS 'Unit new recipe lines for this item start in (same dimension as base_unit_code); NULL = the client display unit.';
COMMENT ON COLUMN app.recipe_lines.unit_code IS 'Unit the line quantity was entered in and is shown in; quantities are stored in base units.';

-- A fixed amount was kept to 0.0001 of the base unit, so 50 mg (0.00005 kg) was stored as
-- 0.0001 kg. The recipe now keeps the amount as written; stock movements still round to
-- 0.0001 when the material is consumed.
ALTER TABLE app.recipe_lines ALTER COLUMN qty_per_batch_base TYPE numeric(18,8);
