-- 035_item_recipe_target_price.sql — an item's estimated cost per recipe unit (2026-12-16).
--
-- The owner's request: when a product and its recipe are being set up, the cost of making
-- the recipe is estimated from what each ingredient is expected to cost. An item now
-- carries that estimate, a price per one of its recipe units (items.recipe_unit_code, or
-- the client display unit when the item names none) — for example $0.085 per mL of a
-- flavor. It is an estimate for planning only: lot costs, standard cost and valuation do
-- not read it. NULL = no estimate. Safe to run again.

ALTER TABLE app.items ADD COLUMN IF NOT EXISTS recipe_target_price numeric(18,6) CHECK (recipe_target_price >= 0);

COMMENT ON COLUMN app.items.recipe_target_price IS 'Estimated cost of the item per recipe unit (recipe_unit_code, else the client display unit), for estimating what a recipe costs to make; NULL = no estimate.';
