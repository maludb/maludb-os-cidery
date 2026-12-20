-- 044_company_details.sql — the company's address and logo, for the documents it sends (2026-12-21).
--
-- The owner's request: the purchase order PDF (document.php) carries the company's address and logo. They are
-- kept with the organization's settings (Setup, Organization):
--
--   client_settings.address, phone, email   printed under the company name
--   client_logo                             one row: the logo image (PNG or JPEG) — in a table of its own so the
--                                           settings row every request reads stays small
--
-- Safe to run again.

ALTER TABLE app.client_settings ADD COLUMN IF NOT EXISTS address text;
ALTER TABLE app.client_settings ADD COLUMN IF NOT EXISTS phone text;
ALTER TABLE app.client_settings ADD COLUMN IF NOT EXISTS email text;

CREATE TABLE IF NOT EXISTS app.client_logo (
    id         integer PRIMARY KEY DEFAULT 1 CHECK (id = 1),
    mime_type  text NOT NULL CHECK (mime_type IN ('image/png', 'image/jpeg')),
    data       bytea NOT NULL,
    updated_at timestamptz NOT NULL DEFAULT now()
);

COMMENT ON COLUMN app.client_settings.address IS 'The company''s address as printed on documents it sends (purchase orders).';
COMMENT ON TABLE app.client_logo IS 'The company''s logo for documents it sends; at most one row.';
