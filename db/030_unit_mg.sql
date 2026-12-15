-- 030_unit_mg.sql — milligram joins the units (mass; kilogram is the base), so an item kept in kg
-- can be bought, quoted and ordered in mg. The units a purchase offers are then mL, L, hL, gal …
-- for a volume item; mg, g, kg … for a mass item; ea for a counted one.
SET search_path = app, public;
INSERT INTO app.units (code, name, dimension, to_base_factor, is_base, display_order)
VALUES ('mg', 'milligram', 'mass', 0.000001, false, 32)
ON CONFLICT (code) DO NOTHING;
