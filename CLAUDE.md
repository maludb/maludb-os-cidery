# Cidery — CLAUDE.md

A memory-first inventory, receiving and production application for small cideries, built with the `htmx-php-builder`
plugin (PHP 8.3 + HTMX + Bootstrap 5.3 nxl, PostgreSQL 17 + MaluDB, Python MCP servers). The build's record is `docs/`
(phases 0–4, customer orders). The repository is `github.com/maludb/maludb-os-cidery` (moved 2026-10-04 from
`maludb-ed/beverage-process`); it is one of the applications of the MaluDB Business OS suite.

## Two ways to run it (decided 2026-10-04, `docs/os-adoption.md`)

- **Standalone** (`OS_ENABLED` unset): exactly the product the README describes — its own login with TOTP and Google,
  one database per client provisioned by `deploy/provision-client.sh`, its own assistant and actions servers under
  `services/`, configuration in `config/local.php` + `config/services.env`.
- **Beside the Business OS kernel** (`OS_ENABLED=1` in `config/.env`, written by the kernel's installer
  `bin/app_install.php` from `maludb-os.json`): the kernel's hand-off token is the only way in (`/sso`, `/sso/logout`),
  people and their roles come from the kernel's directory (`users.os_member_id`, `users.roles` — `os_roles` is what the kernel last said —, `bin/directory_sync.php`
  every minute), the local account screens are read-only ("Managed in the operating system"), the kernel's actions server
  reaches the handlers with the tenant's tokens in JSON mode (`app/json_mode.php`), the command bar runs Cidery's expert
  in the kernel (`app/os_assistant.php`), activity ships to the tenant's one MaluDB as well as the local memory schema
  (`bin/activity_ingest.php`), and the two read MCP servers accept the kernel's token (`app_roles`) and agents' run tokens.
  The contract is the `maludb-os-integration` plugin; `app/os.php` holds every OS function.

## Rules that outlive the build
- `php-patterns` governs PHP, `design-system` the screens (no modals, with two sanctioned exceptions: the record picker, `app/picker.php`, through which a form chooses a record; and — the owner's decision, 2026-12-16 — a form modal for the add/change form of a list inside a tab, as on the supplier page's Items and Contacts tabs: `.modal[data-form-modal]` in the tab's fragment, handled by the form-modal script in `app/views/layout.php`; 375px), `chat-actions` the command bar. A new
  screen or action goes into `docs/05-action-manifest.md` first; then `services/actions_mcp/build_manifest.py` (the
  standalone manifest) and `php bin/build_action_registry.php` (the kernel's registry) — commit both outputs.
- Roles (2026-12-15, `docs/20-user-roles.md`, `db/024_roles.sql`): a role is (application, function) — "cidery, purchasing"; a person holds a
  SET (`users.roles`); what a role gives is the catalogue's rows (`app.app_roles`, `app.app_rights`, `app.app_role_rights`). Code never names
  a role: a screen asks `require_right('<function>.read')`, a write `require_right('<function>.write')`, a button `user_has_right()`, a menu
  item its `rights`, a records/activity tool its entry in `services/common/tool_rights.py`. A new function is new catalogue rows in a new
  `db/` file, then the kernel's "Read roles from the application". Proof: `scripts/prove-roles.sh` (scratch checkout, a `*_prove*` database).
- Every POST handler: `require_post()` + `verify_csrf()` + `require_right(...)` + `log_activity()`. A handler keeps
  answering HTMX; JSON mode translates it for the kernel — a handler that needs to say more than its HTML does calls
  `emit_action_status()`.
- Schema changes are new numbered files in `db/` (never edit an applied one); `db/020_grants.sql` is re-run after
  every file; `deploy/os-provision.sh` applies what is new on the kernel's install, `deploy/provision-client.sh` on a
  standalone client.
- The books (2026-12-18, `docs/23-accounting-outbox.md`, `db/038`): Cidery names no ledger and no account number. What the company's
  ledger must hold is an immutable event in `app.accounting_events`, written in the posting's own transaction against account ROLES
  (`app/accounting.php`; suppliers and customers by trigger); a connector outside this repository reads `/api/v1/accounting/` with an
  accounting token and posts to whatever ledger the company keeps. A new posting step of `docs/22` gets its `accounting_…_event()`.
  Supplier bills and customer invoices leave the same way, always as DRAFTS for the ledger's people (2026-12-19, `db/039`): a posted
  receipt writes its bill, a posted shipment against a priced order its invoice. Proof: `scripts/prove-accounting-outbox.sh`,
  `scripts/prove-accounting-documents.sh`.
- Secrets: `config/local.php`, `config/services.env`, `config/.env` — all gitignored; nothing in the repository holds a
  credential. The kernel's keys (`ACTION_TOKEN_KEY`, `ACTIONS_RELAY_KEY`, `OS_APPLICATION_TOKEN`) are the installer's to write.
- The MCP library is `mcp` 2.x (`MCPServer`); the kernel's middleware contract is in `services/common/auth.py`.

## Proofs
`docs/os-adoption-proofs.md` (what was run, against which database, with what result). Standalone regression:
`scripts/conformance.sh`, `services/.venv/bin/python -m records_mcp.test_client --suite`.
- `scripts/prove-picker.sh` — the record picker (2026-10-09, `docs/18-record-picker.md`): the endpoint, the converted forms, a purchase order saved
  through the hidden inputs; runs under `php -S` on a scratch checkout whose `config/.env` names `cidery_dev` (it refuses the live database).
- `scripts/prove-po-details.sh` — purchasing details (2026-12-20, `db/040`): an item's purchase description, manufacturer and named details
  (`app.item_details`) and a supplier's notes for the item (`supplier_items.po_notes`) are set once and copied onto purchase order lines when the
  order is saved (`purchase_order_lines.item_details`, `supplier_notes`), so an approved order keeps saying what was ordered; `purchase_orders.shipping_cost`
  is the supplier's charge for the whole order.
- `scripts/prove-receipt-shipping.sh` — landed cost (2026-12-20, `db/041`): posting a receipt against an order takes a share of the order's shipping
  by value received (the receipt that completes the order takes the rest; `receipt_shipping_shares()` in `app/features/receipts/queries.php`), spreads
  it over the lines by value, and adds it to each lot's unit cost. The receipt line keeps the purchase price; the receipt's journal and draft bill
  (a `Shipping` line) carry the same total. An order closed short leaves its untaken shipping out of lot costs.
- `scripts/prove-po-changes.sh` — changing an approved order (2026-12-21, `db/042`, `app/features/purchase-orders/amend.php`): an open or partly
  received order is changed in place (lines keep their ids; supplier and premises fixed; a line a receipt names keeps its item, stays, and cannot go
  below what was received), stays approved, and each save that changes something is one revision in `app.purchase_order_changes` (immutable), shown
  on the order's Changes tab. Drafts are not logged; closed and cancelled orders cannot be changed.
- `scripts/prove-po-pdf.sh` — the purchase order document (2026-12-21, `db/043`, `app/features/purchase-orders/document.php`, dompdf via composer):
  `/purchase-orders/{id}/pdf` renders `app/views/purchase-orders/document.php` to PDF (a draft or cancelled order is stamped); `POST …/email` sends it
  through MaluMail as an attachment (replies to the sender; a copy is a second message) for an approved order only and records the send in
  `app.purchase_order_sends`. Its letterhead — company name, address, phone, email, logo — is Setup, Organization (`db/044`: `client_settings.address/phone/email`, `app.client_logo`). The proof refuses to run with a MaluMail key in its scratch `config/.env` — it must never send real mail.
