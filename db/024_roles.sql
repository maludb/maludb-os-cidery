-- 024_roles.sql — user roles as (application, function) (2026-12-15; docs/20-user-roles.md).
--
-- A role is two parts: the application (`cidery` — the kernel grants a role ON this application; standalone there is
-- only this one) and the function (`purchasing`, `receiving`, …). The key stored and published is the function; the
-- application is where the catalogue lives. People read it as "cidery, purchasing".
--
-- A person holds a SET of roles (users.roles). What a role lets a person do is the catalogue's to say: every function
-- has a read right (see its screens) and a write right (change its records); a role is a bundle of rights. The gates
-- in PHP ask for rights (require_right), never for a role's name, so regrouping is a change to these rows only.
--
-- Replaces db/021's seven roles: owner → admin; production → processing + packaging; receiving → purchasing +
-- receiving + inventory; sales → sales + shipping; quality, compliance and viewer keep their names.

-- 1. The set a person holds ---------------------------------------------------------------------------------
ALTER TABLE app.users ADD COLUMN IF NOT EXISTS roles text[] NOT NULL DEFAULT '{}';

-- users.role stays as the one "first" role (lists, sorting, the assistant's request body); the set is what is enforced.
ALTER TABLE app.users DROP CONSTRAINT IF EXISTS users_role_check;

UPDATE app.users SET roles = CASE role
        WHEN 'owner'      THEN ARRAY['admin']
        WHEN 'production' THEN ARRAY['processing', 'packaging']
        WHEN 'receiving'  THEN ARRAY['purchasing', 'receiving', 'inventory']
        WHEN 'sales'      THEN ARRAY['sales', 'shipping']
        ELSE ARRAY[role] END
 WHERE roles = '{}';
UPDATE app.users SET role = CASE role WHEN 'owner' THEN 'admin' WHEN 'production' THEN 'processing' ELSE role END
 WHERE role IN ('owner', 'production');
-- What the kernel granted under the old keys, until its next word (the feed re-sends every holder after a refresh).
UPDATE app.users SET os_roles = (
        SELECT COALESCE(array_agg(DISTINCT n ORDER BY n), '{}') FROM unnest(os_roles) o,
               LATERAL unnest(CASE o WHEN 'owner'      THEN ARRAY['admin']
                                     WHEN 'production' THEN ARRAY['processing', 'packaging']
                                     WHEN 'receiving'  THEN ARRAY['purchasing', 'receiving', 'inventory']
                                     WHEN 'sales'      THEN ARRAY['sales', 'shipping']
                                     ELSE ARRAY[o] END) n)
 WHERE os_roles && ARRAY['owner', 'production', 'receiving', 'sales'];
UPDATE app.users SET roles = os_roles WHERE os_member_id IS NOT NULL AND os_roles <> '{}';

ALTER TABLE app.users ADD CONSTRAINT users_role_check
    CHECK (role IN ('admin', 'purchasing', 'receiving', 'inventory', 'processing', 'packaging', 'quality', 'compliance', 'sales', 'shipping', 'viewer'));
ALTER TABLE app.users ALTER COLUMN role SET DEFAULT 'viewer';
CREATE INDEX IF NOT EXISTS users_roles_gin ON app.users USING gin (roles);

-- 2. The catalogue: rights ---------------------------------------------------------------------------------------
DELETE FROM app.app_role_rights;
DELETE FROM app.app_rights;
INSERT INTO app.app_rights (right_key, description, sort_order) VALUES
    ('purchasing.read',  'See purchasing: purchase orders, vendors, items and item classes, suggested purchases',                       10),
    ('purchasing.write', 'Purchasing: create, change and approve purchase orders; add and edit vendors; add and edit items (ingredients and materials) and item classes', 11),
    ('receiving.read',   'See receiving: receipts, lots, projected receipts',                                                           20),
    ('receiving.write',  'Receiving: receive against purchase orders, post receipts, put away, create lots',                            21),
    ('inventory.read',   'See inventory: on hand, movements, reorder, rack board, tank view, transfers, adjustments, counts, valuation', 30),
    ('inventory.write',  'Inventory: transfers, adjustments and stock counts (an admin approves adjustments and counts)',              31),
    ('processing.read',  'See processing: products and recipes, production orders, equipment schedule, press runs, tank board, batches, vessels, equipment, standard costs, yield and cost reports', 40),
    ('processing.write', 'Processing: products, recipes, production orders, press runs, batches, vessels, equipment and reservations',  41),
    ('packaging.read',   'See packaging: packaging runs and configurations, finished goods, kegs, the packaging queue',                 50),
    ('packaging.write',  'Packaging: packaging runs and configurations, kegs, packaging a customer order, equipment reservations',      51),
    ('quality.read',     'See quality: lab readings, sensory panels, specifications, the release queue, trace',                         60),
    ('quality.write',    'Quality: lab readings, sensory, specifications, certificates, releases',                                      61),
    ('compliance.read',  'See compliance: label approvals, TTB reports, trace',                                                         70),
    ('compliance.write', 'Compliance: TTB reports, reason codes, label approvals, tax classes, loss approvals, removals',              71),
    ('sales.read',       'See sales: customers, customer orders, standing orders, projections and forecast, order history',             80),
    ('sales.write',      'Sales: customers, customer orders, standing orders, order import, forecast',                                  81),
    ('shipping.read',    'See shipping: removals',                                                                                      90),
    ('shipping.write',   'Shipping: ship customer orders, removals, keg returns',                                                       91),
    ('activity.read',    'See the activity log: what everyone did',                                                                     95),
    ('cidery.admin',     'Run the cidery: users, organization settings, premises, locations, racks, standard costs, AI access tokens; approve adjustments and counts — everything', 99);

-- 3. The catalogue: roles (application "cidery", function = role_key) ------------------------------------------------
-- The old keys go: a role is retired by no longer publishing it (roles-and-rights.md §3 — the kernel withdraws it).
DELETE FROM app.app_roles WHERE role_key IN ('owner', 'production');
INSERT INTO app.app_roles (role_key, name, description, capability, is_admin, sort_order) VALUES
    ('viewer',     'Viewer',     'Sees everything, changes nothing.',                                                             'read',  false, 10),
    ('purchasing', 'Purchasing', 'Creates and approves purchase orders, adds and edits vendors, adds and edits ingredients and materials.', 'write', false, 20),
    ('receiving',  'Receiving',  'Receives fruit and materials against purchase orders, posts receipts, puts stock away.',         'write', false, 30),
    ('inventory',  'Inventory',  'Transfers, adjustments and stock counts.',                                                       'write', false, 40),
    ('processing', 'Processing', 'Makes the cider: products and recipes, production orders, press runs, batches, vessels and equipment.', 'write', false, 50),
    ('packaging',  'Packaging',  'Packaging runs and configurations, kegs, packaging customer orders.',                            'write', false, 60),
    ('quality',    'Quality',    'Lab and sensory readings, specifications, releases.',                                            'write', false, 70),
    ('compliance', 'Compliance', 'TTB reports, reason codes, label approvals, removals.',                                          'write', false, 80),
    ('sales',      'Sales',      'Customers, customer orders, standing orders, forecast.',                                         'write', false, 90),
    ('shipping',   'Shipping',   'Ships customer orders, records removals and keg returns.',                                       'write', false, 100),
    ('admin',      'Admin',      'Runs the cidery: everything, plus users, settings, approvals of adjustments and counts, AI access tokens.', 'admin', true, 110)
ON CONFLICT (role_key) DO UPDATE SET name = EXCLUDED.name, description = EXCLUDED.description, capability = EXCLUDED.capability,
                                     is_admin = EXCLUDED.is_admin, sort_order = EXCLUDED.sort_order;

-- 4. The catalogue: what each role gives. A function's own read + write, and the reads of what it works from. -----------
INSERT INTO app.app_role_rights (role_key, right_key)
SELECT r.role_key, x.right_key
  FROM (VALUES
    ('purchasing', ARRAY['purchasing.read', 'purchasing.write', 'receiving.read', 'inventory.read']),
    ('receiving',  ARRAY['receiving.read', 'receiving.write', 'purchasing.read', 'inventory.read']),
    ('inventory',  ARRAY['inventory.read', 'inventory.write', 'purchasing.read', 'receiving.read']),
    ('processing', ARRAY['processing.read', 'processing.write', 'purchasing.read', 'receiving.read', 'inventory.read', 'packaging.read', 'quality.read']),
    ('packaging',  ARRAY['packaging.read', 'packaging.write', 'processing.read', 'inventory.read', 'quality.read', 'sales.read']),
    ('quality',    ARRAY['quality.read', 'quality.write', 'receiving.read', 'inventory.read', 'processing.read', 'packaging.read']),
    ('sales',      ARRAY['sales.read', 'sales.write', 'inventory.read', 'packaging.read', 'shipping.read']),
    ('shipping',   ARRAY['shipping.read', 'shipping.write', 'sales.read', 'inventory.read', 'packaging.read'])
  ) AS r (role_key, rights), LATERAL unnest(r.rights) AS x (right_key);
-- Viewer: every read. Compliance: every read, and its own write. Admin: everything.
INSERT INTO app.app_role_rights (role_key, right_key)
    SELECT 'viewer', right_key FROM app.app_rights WHERE right_key LIKE '%.read';
INSERT INTO app.app_role_rights (role_key, right_key)
    SELECT 'compliance', right_key FROM app.app_rights WHERE right_key LIKE '%.read' OR right_key = 'compliance.write';
INSERT INTO app.app_role_rights (role_key, right_key)
    SELECT 'admin', right_key FROM app.app_rights;

-- 5. One answer for SQL: does this user hold this right? (PHP reads the same two tables once per request.) -----------
CREATE OR REPLACE FUNCTION app.user_has_right(p_user_id bigint, p_right text) RETURNS boolean
LANGUAGE sql STABLE AS $$
    SELECT EXISTS (SELECT 1 FROM app.users u JOIN app.app_role_rights rr ON rr.role_key = ANY (u.roles)
                    WHERE u.id = p_user_id AND u.status = 'active' AND rr.right_key = p_right);
$$;
