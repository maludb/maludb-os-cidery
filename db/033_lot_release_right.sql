-- 033_lot_release_right.sql — purchasing, receiving and inventory release lots too (2026-12-16; docs/20-user-roles.md).
--
-- The owner's decision: a lot received into quarantine is released by the people who bought, received or keep it,
-- not only by quality. Recording a lot's release decision (release, hold, reject, back to quarantine) was asked of
-- quality.write, which also carries lab readings, specifications, certificates and batch releases — too much to hand
-- over. It now asks a right of its own, so the catalogue says who decides on a lot:
--   lots.release   record a release decision on a lot
-- Batch releases, a lot's attributes and its certificates stay with quality.write.
INSERT INTO app.app_rights (right_key, description, sort_order) VALUES
    ('lots.release', 'Record a release decision on a lot: release, hold, reject or return to quarantine', 62)
ON CONFLICT (right_key) DO UPDATE SET description = EXCLUDED.description, sort_order = EXCLUDED.sort_order;

INSERT INTO app.app_role_rights (role_key, right_key)
    SELECT r.role_key, 'lots.release' FROM (VALUES ('admin'), ('quality'), ('purchasing'), ('receiving'), ('inventory')) r (role_key)
ON CONFLICT DO NOTHING;
