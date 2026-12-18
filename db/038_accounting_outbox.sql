-- 038_accounting_outbox.sql — the accounting outbox (2026-12-18, docs/23-accounting-outbox.md).
--
-- The owner's decision: the company's general ledger may be any system (the MaluOS General Ledger, NetSuite,
-- QuickBooks, Xero). Cidery therefore names no ledger and no account number. What must reach the books is written
-- here, in the transaction that posts the document, as an immutable event in the ledger's-neutral terms of
-- docs/22-gl-journal-entries.md: amounts against account ROLES. A connector outside Cidery (run by the Cidery
-- accounting agent) reads the events through /api/v1/accounting/, posts each to whatever ledger the company keeps,
-- and writes that ledger's answer back into accounting_event_deliveries.
--
-- Safe to run again.
SET search_path = app, public;
BEGIN;

-- ---- the account roles: what an amount is, never which account number it lands on ---------------------------------
CREATE TABLE IF NOT EXISTS app.accounting_roles (
    code          text PRIMARY KEY CHECK (code ~ '^[a-z][a-z0-9_]{2,49}$'),
    name          text NOT NULL,
    account_type  text NOT NULL CHECK (account_type IN ('asset', 'liability', 'equity', 'income', 'expense')),
    is_inventory  boolean NOT NULL DEFAULT false,      -- an item class may be kept in it
    suggested_code text,                               -- the account number docs/22 proposes; a hint for the connector's mapping, nothing here reads it
    description   text,
    display_order integer NOT NULL DEFAULT 100
);
INSERT INTO app.accounting_roles (code, name, account_type, is_inventory, suggested_code, description, display_order) VALUES
    ('accounts_receivable',          'Accounts receivable',          'asset',     false, '1200', 'What customers owe.', 10),
    ('inventory_raw_materials',      'Raw materials inventory',      'asset',     true,  '1410', 'Fruit, yeast, additives, flavors, sweeteners and consumables on hand.', 20),
    ('inventory_packaging',          'Packaging materials inventory','asset',     true,  '1420', 'Cans, lids, cartons and other packaging on hand.', 30),
    ('inventory_juice',              'Juice inventory',              'asset',     true,  '1430', 'Pressed and purchased juice and intermediates, before a batch is pitched.', 40),
    ('work_in_process',              'Work in process',              'asset',     false, '1440', 'Batches from pitching until they are packaged.', 50),
    ('inventory_finished_goods',     'Finished goods inventory',     'asset',     true,  '1450', 'Packaged product on hand.', 60),
    ('accounts_payable',             'Accounts payable',             'liability', false, '2000', 'What suppliers are owed.', 70),
    ('goods_received_not_invoiced',  'Goods received not invoiced',  'liability', false, '2050', 'Receipts posted here, cleared by the supplier''s bill in the ledger.', 80),
    ('excise_tax_payable',           'Excise tax payable',           'liability', false, '2150', 'Excise owed on taxable removals.', 90),
    ('opening_balance_equity',       'Opening balance equity',       'equity',    false, '3050', 'The other side of opening inventory balances.', 100),
    ('sales_revenue',                'Sales revenue',                'income',    false, '4000', 'Sales of product.', 110),
    ('cost_of_goods_sold',           'Cost of goods sold',           'expense',   false, '5000', 'The cost of product sold.', 120),
    ('purchase_price_variance',      'Purchase price variance',      'expense',   false, '5100', 'A supplier''s bill against the cost its receipt was posted at.', 130),
    ('overhead_applied',             'Overhead applied',             'expense',   false, '5200', 'Overhead absorbed into batches at pitching (contra to the overhead expenses).', 140),
    ('production_loss',              'Production loss',              'expense',   false, '5300', 'Batch losses needing approval, dumped batches, packaging line loss.', 150),
    ('inventory_adjustments',        'Inventory adjustments',        'expense',   false, '5400', 'Stock adjustments and count corrections.', 160),
    ('inventory_loss',               'Inventory loss',               'expense',   false, '5500', 'Breakage, destruction, damage, spills and expiry.', 170),
    ('samples_and_promotional',      'Samples and promotional',      'expense',   false, '6450', 'Product removed for samples, testing and family use.', 180),
    ('excise_tax',                   'Excise tax',                   'expense',   false, '6700', 'Excise on tax-paid removals.', 190)
ON CONFLICT (code) DO NOTHING;

-- ---- which inventory an item class is kept in ------------------------------------------------------------------------
ALTER TABLE app.item_classes
    ADD COLUMN IF NOT EXISTS inventory_role text NOT NULL DEFAULT 'inventory_raw_materials' REFERENCES app.accounting_roles(code);
COMMENT ON COLUMN app.item_classes.inventory_role IS 'The accounting role (an inventory one) this class''s stock is carried in; a new class starts as raw materials.';

-- The classes as docs/22 sorts them; only rows still on the default, so a second run changes nothing a person chose.
ALTER TABLE app.item_classes DISABLE TRIGGER item_classes_guard;
UPDATE app.item_classes SET inventory_role = CASE
        WHEN code IN ('packaging', 'cl', 'returnable_asset') OR kind = 'packaging' THEN 'inventory_packaging'
        WHEN code IN ('juice', 'intermediate') OR kind = 'in_process'             THEN 'inventory_juice'
        WHEN code = 'finished_good' OR kind = 'product'                             THEN 'inventory_finished_goods'
        ELSE 'inventory_raw_materials' END
 WHERE inventory_role = 'inventory_raw_materials'
   AND NOT EXISTS (SELECT 1 FROM app.schema_migrations WHERE file = '038_accounting_outbox.sql');
ALTER TABLE app.item_classes ENABLE TRIGGER item_classes_guard;

CREATE OR REPLACE FUNCTION app.item_classes_inventory_role_check() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF NOT EXISTS (SELECT 1 FROM app.accounting_roles r WHERE r.code = NEW.inventory_role AND r.is_inventory) THEN
        RAISE EXCEPTION '% is not an inventory role', NEW.inventory_role;
    END IF;
    RETURN NEW;
END$$;
DROP TRIGGER IF EXISTS item_classes_inventory_role ON app.item_classes;
CREATE TRIGGER item_classes_inventory_role BEFORE INSERT OR UPDATE OF inventory_role ON app.item_classes
    FOR EACH ROW EXECUTE FUNCTION app.item_classes_inventory_role_check();

-- ---- the events ---------------------------------------------------------------------------------------------------
-- kind 'party'   : a supplier or customer as it now stands (the ledger's vendor / customer follows the newest one).
-- kind 'journal' : one balanced journal for one posted document (decision 3 of docs/22), or the mirror of one.
-- event_key is what the ledger is given as its idempotency reference: the same event sent twice is one record there.
CREATE TABLE IF NOT EXISTS app.accounting_events (
    id                bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    event_key         text NOT NULL UNIQUE CHECK (event_key ~ '^[a-z0-9_:.-]{3,120}$'),
    kind              text NOT NULL CHECK (kind IN ('party', 'journal')),
    source_type       text NOT NULL,                    -- supplier, customer, goods_receipt, …
    source_id         bigint NOT NULL,
    source_number     text,                             -- GR-00003; a party's name
    occurred_on       date NOT NULL,                    -- the accounting date, in the client's time zone
    premises_id       bigint REFERENCES app.premises(id),
    currency          text NOT NULL DEFAULT 'USD' CHECK (currency ~ '^[A-Z]{3}$'),
    amount            numeric(18,2),                    -- a journal's total debits (= total credits); NULL for a party
    reverses_event_id bigint REFERENCES app.accounting_events(id),
    payload           jsonb NOT NULL,                   -- the whole event as the connector reads it (docs/23)
    created_by        bigint REFERENCES app.users(id),
    created_at        timestamptz NOT NULL DEFAULT now(),
    CHECK ((kind = 'journal') = (amount IS NOT NULL))
);
CREATE INDEX IF NOT EXISTS accounting_events_source_idx ON app.accounting_events (source_type, source_id, id);

-- An event is a fact about a moment: it is never changed or removed. A correction is a new event.
CREATE OR REPLACE FUNCTION app.accounting_events_immutable() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    RAISE EXCEPTION 'Accounting event % is immutable: a correction is a new event', OLD.event_key;
END$$;
DROP TRIGGER IF EXISTS accounting_events_immutable ON app.accounting_events;
CREATE TRIGGER accounting_events_immutable BEFORE UPDATE OR DELETE ON app.accounting_events
    FOR EACH ROW EXECUTE FUNCTION app.accounting_events_immutable();
DROP TRIGGER IF EXISTS accounting_events_no_truncate ON app.accounting_events;
CREATE TRIGGER accounting_events_no_truncate BEFORE TRUNCATE ON app.accounting_events
    FOR EACH STATEMENT EXECUTE FUNCTION app.accounting_events_immutable();

-- A journal balances and names only known roles, whatever wrote it.
CREATE OR REPLACE FUNCTION app.accounting_events_check() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE dr numeric; cr numeric; bad text; n integer;
BEGIN
    IF NEW.kind <> 'journal' THEN
        RETURN NEW;
    END IF;
    SELECT count(*), coalesce(sum((l->>'debit')::numeric), 0), coalesce(sum((l->>'credit')::numeric), 0),
           min(l->>'role') FILTER (WHERE NOT EXISTS (SELECT 1 FROM app.accounting_roles r WHERE r.code = l->>'role'))
      INTO n, dr, cr, bad
      FROM jsonb_array_elements(NEW.payload->'lines') l;
    IF n < 2 THEN
        RAISE EXCEPTION 'Journal event % needs at least two lines', NEW.event_key;
    END IF;
    IF bad IS NOT NULL THEN
        RAISE EXCEPTION 'Journal event % names an unknown role (%)', NEW.event_key, bad;
    END IF;
    IF dr <> cr OR dr <> NEW.amount OR dr <= 0 THEN
        RAISE EXCEPTION 'Journal event % does not balance (debits %, credits %, amount %)', NEW.event_key, dr, cr, NEW.amount;
    END IF;
    RETURN NEW;
END$$;
DROP TRIGGER IF EXISTS accounting_events_check ON app.accounting_events;
CREATE TRIGGER accounting_events_check BEFORE INSERT ON app.accounting_events
    FOR EACH ROW EXECUTE FUNCTION app.accounting_events_check();

-- ---- the tokens a connector reads the outbox with ------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS app.accounting_tokens (
    id           bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    label        text NOT NULL,
    token_hash   text NOT NULL UNIQUE,                  -- sha256 of the raw token; the raw token is shown once and never kept
    token_hint   text NOT NULL,                         -- its last four characters
    created_by   bigint REFERENCES app.users(id),
    created_at   timestamptz NOT NULL DEFAULT now(),
    last_used_at timestamptz,
    last_used_ip text,
    use_count    bigint NOT NULL DEFAULT 0,
    expires_at   timestamptz,
    revoked_at   timestamptz
);

-- ---- where each event stands with the ledger -------------------------------------------------------------------------
-- pending   : not in the ledger yet (a failed attempt that may be tried again stays pending, with its error)
-- delivered : the ledger has it; ledger_record_id is the ledger's own id
-- failed    : the connector gave up; a person or the agent must decide (requeue or skip)
-- skipped   : decided not to send (with the reason)
CREATE TABLE IF NOT EXISTS app.accounting_event_deliveries (
    event_id           bigint PRIMARY KEY REFERENCES app.accounting_events(id),
    status             text NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'delivered', 'failed', 'skipped')),
    attempts           integer NOT NULL DEFAULT 0,
    last_attempt_at    timestamptz,
    last_error         text,
    ledger             text,                            -- which system took it: maluos-gl, netsuite, …
    ledger_record_type text,                            -- journal_entry, vendor, customer, …
    ledger_record_id   text,
    ledger_url         text,
    delivered_at       timestamptz,
    note               text,                            -- why it was skipped or requeued
    token_id           bigint REFERENCES app.accounting_tokens(id),
    updated_at         timestamptz NOT NULL DEFAULT now(),
    CHECK (status <> 'delivered' OR (ledger IS NOT NULL AND ledger_record_id IS NOT NULL AND delivered_at IS NOT NULL))
);
CREATE INDEX IF NOT EXISTS accounting_event_deliveries_open_idx ON app.accounting_event_deliveries (event_id) WHERE status IN ('pending', 'failed');

CREATE OR REPLACE FUNCTION app.accounting_events_open_delivery() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    INSERT INTO app.accounting_event_deliveries (event_id) VALUES (NEW.id);
    RETURN NEW;
END$$;
DROP TRIGGER IF EXISTS accounting_events_open_delivery ON app.accounting_events;
CREATE TRIGGER accounting_events_open_delivery AFTER INSERT ON app.accounting_events
    FOR EACH ROW EXECUTE FUNCTION app.accounting_events_open_delivery();

DROP TRIGGER IF EXISTS accounting_event_deliveries_touch ON app.accounting_event_deliveries;
CREATE TRIGGER accounting_event_deliveries_touch BEFORE UPDATE ON app.accounting_event_deliveries
    FOR EACH ROW EXECUTE FUNCTION app.touch_updated_at();

-- ---- the currency the books are kept in -----------------------------------------------------------------------------
ALTER TABLE app.client_settings ADD COLUMN IF NOT EXISTS currency text NOT NULL DEFAULT 'USD' CHECK (currency ~ '^[A-Z]{3}$');

-- ---- suppliers and customers: an event whenever what a ledger keeps of one changes -----------------------------------
-- In the database, not in PHP, so every writer is covered (the screens, the order import, the actions server). The
-- party's name to every ledger is its ref, "supplier:12" / "customer:7". An identical snapshot writes nothing.
CREATE OR REPLACE FUNCTION app.accounting_party_event(p_kind text, p_row jsonb, p_deleted boolean DEFAULT false) RETURNS bigint
LANGUAGE plpgsql AS $$
DECLARE
    v_id    bigint := (p_row->>'id')::bigint;
    v_party jsonb;
    v_last  jsonb;
    v_n     integer;
    v_key   text;
    v_cur   text := COALESCE((SELECT currency FROM app.client_settings WHERE id = 1), 'USD');
    v_tz    text := COALESCE((SELECT timezone FROM app.client_settings WHERE id = 1), 'UTC');
    v_event bigint;
BEGIN
    IF p_kind NOT IN ('supplier', 'customer') THEN
        RAISE EXCEPTION 'A party is a supplier or a customer, not %', p_kind;
    END IF;
    PERFORM pg_advisory_xact_lock(hashtext('accounting:' || p_kind || ':' || v_id));
    v_party := jsonb_build_object(
        'type', p_kind, 'ledger_record', CASE p_kind WHEN 'supplier' THEN 'vendor' ELSE 'customer' END,
        'ref', p_kind || ':' || v_id, 'id', v_id,
        'name', btrim(p_row->>'name'), 'category', NULLIF(btrim(COALESCE(p_row->>'kind', '')), ''),
        'contact_name', NULLIF(btrim(COALESCE(p_row->>'contact_name', '')), ''), 'email', NULLIF(btrim(COALESCE(p_row->>'email', '')), ''),
        'phone', NULLIF(btrim(COALESCE(p_row->>'phone', '')), ''), 'address', NULLIF(btrim(COALESCE(p_row->>'address', '')), ''),
        'active', NOT p_deleted AND COALESCE((p_row->>'active')::boolean, true), 'deleted', p_deleted);
    SELECT count(*), (array_agg(e.payload->'party' ORDER BY e.id DESC))[1] INTO v_n, v_last
      FROM app.accounting_events e WHERE e.kind = 'party' AND e.source_type = p_kind AND e.source_id = v_id;
    IF v_last IS NOT DISTINCT FROM v_party THEN
        RETURN NULL;
    END IF;
    v_key := p_kind || ':' || v_id || ':v' || (v_n + 1);
    INSERT INTO app.accounting_events (event_key, kind, source_type, source_id, source_number, occurred_on, currency, payload)
    VALUES (v_key, 'party', p_kind, v_id, v_party->>'name', (now() AT TIME ZONE v_tz)::date, v_cur,
            jsonb_build_object('version', 1, 'kind', 'party', 'key', v_key, 'currency', v_cur, 'party', v_party))
    RETURNING id INTO v_event;
    RETURN v_event;
END$$;

CREATE OR REPLACE FUNCTION app.accounting_party_trigger() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        PERFORM app.accounting_party_event(TG_ARGV[0], to_jsonb(OLD), true);
        RETURN OLD;
    END IF;
    PERFORM app.accounting_party_event(TG_ARGV[0], to_jsonb(NEW), false);
    RETURN NEW;
END$$;
DROP TRIGGER IF EXISTS suppliers_accounting_event ON app.suppliers;
CREATE TRIGGER suppliers_accounting_event AFTER INSERT OR UPDATE OR DELETE ON app.suppliers
    FOR EACH ROW EXECUTE FUNCTION app.accounting_party_trigger('supplier');
DROP TRIGGER IF EXISTS customers_accounting_event ON app.customers;
CREATE TRIGGER customers_accounting_event AFTER INSERT OR UPDATE OR DELETE ON app.customers
    FOR EACH ROW EXECUTE FUNCTION app.accounting_party_trigger('customer');

-- Everyone who was here before the outbox.
SELECT count(app.accounting_party_event('supplier', to_jsonb(s))) FROM (SELECT * FROM app.suppliers ORDER BY id) s;
SELECT count(app.accounting_party_event('customer', to_jsonb(c))) FROM (SELECT * FROM app.customers ORDER BY id) c;

COMMIT;
