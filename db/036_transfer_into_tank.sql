-- 036_transfer_into_tank.sql — a transfer can put its liquid into a named tank (2026-12-17).
--
-- The owner's request: bought juice is received on the dock and pumped into a bulk tank.
-- A transfer moved stock between locations only, and a tank is a vessel inside a location,
-- so the tank board kept showing the tank empty. A transfer can now name the vessel at its
-- destination the liquid goes into; posting it opens a vessel occupancy for the lot, as a
-- press run does for the juice it makes. NULL = a plain move between locations, as before.
-- Safe to run again.

ALTER TABLE app.inventory_transfers ADD COLUMN IF NOT EXISTS to_vessel_id bigint REFERENCES app.vessels(id);

COMMENT ON COLUMN app.inventory_transfers.to_vessel_id IS 'Vessel at the destination location the transferred lot goes into (one line, a liquid); NULL = a plain move between locations.';
