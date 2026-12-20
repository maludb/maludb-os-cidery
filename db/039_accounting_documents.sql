-- 039 — the outbox carries documents for the ledger's payables and receivables, not only parties and journals
-- (docs/23-accounting-outbox.md; the owner, 2026-12-19: "customer invoices and draft supplier bills, both as drafts").
--
--   kind 'bill'    : what a supplier is owed for one posted receipt — the ledger's DRAFT vendor bill, each line clearing
--                    the accrual the receipt's journal made (role goods_received_not_invoiced).
--   kind 'invoice' : what a customer owes for one posted shipment against their order — the ledger's DRAFT invoice,
--                    each line to an income role (sales_revenue) at the order's price.
-- Both are always drafts there: a person in the ledger approves the bill against the supplier's paper, issues the invoice.
-- Idempotent; applied as cidery_app like every migration.

ALTER TABLE app.accounting_events DROP CONSTRAINT IF EXISTS accounting_events_kind_check;
ALTER TABLE app.accounting_events ADD CONSTRAINT accounting_events_kind_check CHECK (kind IN ('party', 'journal', 'bill', 'invoice'));
-- (the constraint 038 made is named accounting_events_check, as is its trigger: they are different objects)
ALTER TABLE app.accounting_events DROP CONSTRAINT IF EXISTS accounting_events_check;
ALTER TABLE app.accounting_events DROP CONSTRAINT IF EXISTS accounting_events_amount_check;
ALTER TABLE app.accounting_events ADD CONSTRAINT accounting_events_amount_check CHECK ((kind = 'party') = (amount IS NULL));

-- A journal balances; a bill or an invoice names its party and its lines add up to its amount; all name only known roles.
CREATE OR REPLACE FUNCTION app.accounting_events_check() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE dr numeric; cr numeric; bad text; n integer; total numeric; wrong integer;
BEGIN
    IF NEW.kind = 'party' THEN
        RETURN NEW;
    END IF;
    SELECT count(*), min(l->>'role') FILTER (WHERE NOT EXISTS (SELECT 1 FROM app.accounting_roles r WHERE r.code = l->>'role'))
      INTO n, bad FROM jsonb_array_elements(NEW.payload->'lines') l;
    IF bad IS NOT NULL THEN
        RAISE EXCEPTION 'Accounting event % names an unknown role (%)', NEW.event_key, bad;
    END IF;
    IF NEW.kind = 'journal' THEN
        SELECT coalesce(sum((l->>'debit')::numeric), 0), coalesce(sum((l->>'credit')::numeric), 0) INTO dr, cr
          FROM jsonb_array_elements(NEW.payload->'lines') l;
        IF n < 2 THEN
            RAISE EXCEPTION 'Journal event % needs at least two lines', NEW.event_key;
        END IF;
        IF dr <> cr OR dr <> NEW.amount OR dr <= 0 THEN
            RAISE EXCEPTION 'Journal event % does not balance (debits %, credits %, amount %)', NEW.event_key, dr, cr, NEW.amount;
        END IF;
        RETURN NEW;
    END IF;
    -- a bill or an invoice
    IF n < 1 THEN
        RAISE EXCEPTION 'Document event % needs at least one line', NEW.event_key;
    END IF;
    IF coalesce(NEW.payload->'party'->>'ref', '') !~ (CASE NEW.kind WHEN 'bill' THEN '^supplier:[0-9]+$' ELSE '^customer:[0-9]+$' END) THEN
        RAISE EXCEPTION 'Document event % must name its % (party.ref)', NEW.event_key, CASE NEW.kind WHEN 'bill' THEN 'supplier' ELSE 'customer' END;
    END IF;
    SELECT coalesce(sum((l->>'amount')::numeric), 0),
           count(*) FILTER (WHERE (l->>'amount')::numeric <= 0 OR round((l->>'quantity')::numeric * (l->>'unit_price')::numeric, 2) <> (l->>'amount')::numeric)
      INTO total, wrong FROM jsonb_array_elements(NEW.payload->'lines') l;
    IF wrong > 0 THEN
        RAISE EXCEPTION 'Document event %: every line''s quantity × unit price is its amount, above zero', NEW.event_key;
    END IF;
    IF total <> NEW.amount OR total <> (NEW.payload->>'total')::numeric THEN
        RAISE EXCEPTION 'Document event % does not add up (lines %, amount %)', NEW.event_key, total, NEW.amount;
    END IF;
    RETURN NEW;
END$$;
