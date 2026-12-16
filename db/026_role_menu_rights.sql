-- 026_role_menu_rights.sql — three reads leave the purchasing, receiving and inventory roles (2026-12-15; docs/20-user-roles.md).
--
-- The owner's decision: a person holding purchasing, receiving and inventory sees no Setup, Reports or Planning
-- items. Those screens were open to them through purchasing.read / inventory.read or to anyone signed in; each now
-- asks a right of its own, so the catalogue — not the code — says who sees them:
--   setup.read     the reference lists under Setup: premises, locations, units, reason codes
--   reports.read   the inventory valuation report
--   planning.read  suggested purchases (and the projections page, beside sales.read / processing.read)
-- Items and item classes are purchasing's own records: their menu entries move to the Purchasing group.
INSERT INTO app.app_rights (right_key, description, sort_order) VALUES
    ('setup.read',    'See the reference lists under Setup: premises, locations, units, reason codes',  92),
    ('reports.read',  'See the inventory valuation report',                                              93),
    ('planning.read', 'See suggested purchases and the projections they come from',                      94)
ON CONFLICT (right_key) DO UPDATE SET description = EXCLUDED.description, sort_order = EXCLUDED.sort_order;

-- Admin, viewer and compliance hold every read.
INSERT INTO app.app_role_rights (role_key, right_key)
    SELECT r.role_key, x.right_key FROM (VALUES ('admin'), ('viewer'), ('compliance')) r (role_key),
           (VALUES ('setup.read'), ('reports.read'), ('planning.read')) x (right_key)
ON CONFLICT DO NOTHING;
-- The reference lists stay visible to the functions that saw them and were not asked to lose them.
INSERT INTO app.app_role_rights (role_key, right_key)
    SELECT r.role_key, 'setup.read' FROM (VALUES ('processing'), ('packaging'), ('quality'), ('sales'), ('shipping')) r (role_key)
ON CONFLICT DO NOTHING;
