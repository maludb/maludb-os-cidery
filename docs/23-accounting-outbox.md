# 23 — The accounting outbox

How what happens in Cidery reaches the company's books, whatever system the books are kept in.

## Decisions (the owner, 2026-12-18)

1. **The company may not use the MaluOS General Ledger.** Cidery therefore names no ledger and no account number.
2. **Cidery defines what must be kept in step; something outside it does the keeping.** Three layers:
   - **The outbox (this document, built).** Every record the books need is written here as an immutable event, in the
     database transaction that changes the record. Amounts are against account *roles* ("raw materials inventory"),
     never account numbers. `docs/22-gl-journal-entries.md` is the list of entries; this is how they leave.
   - **Connectors (not in this repository).** A small deterministic adapter per ledger — the MaluOS General Ledger,
     Oracle NetSuite, QuickBooks, Xero, a plain journal export — maps roles to that ledger's accounts, posts each event
     with its key as the idempotency reference, and writes the ledger's record id back here.
   - **The Cidery accounting agent (not in this repository; installable from its own GitHub repository).** It runs the
     connectors as tools and does what needs judgement: setting up a new ledger (proposing the account mapping,
     matching existing vendors and customers), handling exceptions (a closed period, a refused entry), reconciling
     (every event in the ledger; inventory value against the ledger's balances), and reporting. **It never carries
     or computes an amount**: the amounts are the events'.
3. **Journals, bills and invoices only.** A connector posts journal entries, vendors, customers (later bills and
   invoices) — never a ledger's own inventory documents (a NetSuite item receipt, say). Cidery is the only system that
   holds stock.

## What is built (db/038, `app/accounting.php`, `app/accounting_api.php`)

| Piece | Where |
|---|---|
| Account roles (19, each with the account number docs/22 proposes as a hint) | `app.accounting_roles` |
| Which inventory an item class is kept in ("Carried in" on the item class form) | `app.item_classes.inventory_role` |
| The books' currency | `app.client_settings.currency` (USD) |
| The events — immutable; a journal must balance and name known roles | `app.accounting_events` |
| Where each event stands with the ledger | `app.accounting_event_deliveries` |
| The connector's tokens (`cidacct_…`, kept as a hash) | `app.accounting_tokens`, `scripts/accounting-token.php` |
| The API | `/api/v1/accounting/…` (`html/api/v1/accounting/`) |
| Status and backfill from the command line | `scripts/accounting-outbox.php` |
| Proof | `scripts/prove-accounting-outbox.sh` (a scratch checkout, a `*_prove*` database) |

### Events written today

| Event | Key | Written by |
|---|---|---|
| A supplier or customer as it now stands (`kind: party`) | `supplier:12:v3`, `customer:7:v1` | triggers on `app.suppliers` / `app.customers` — every writer is covered; a change the ledger does not keep (notes) writes nothing; a deletion writes a last event, inactive and deleted |
| A posted receipt (`kind: journal`, `entry: receipt`) | `goods_receipt:15` | `post_receipt()` → `accounting_receipt_event()`, in the posting's transaction. A receipt worth nothing writes none |

Every other entry of docs/22 (press run, pitch, additions, losses, packaging, removals, adjustments, reversals) is
still to be written; each is one more `accounting_…_event()` called from its posting function. A reversal is a new
event with `reverses_event_id` and the key `<original>:reversal`.

### A journal event's payload

```json
{
  "version": 1, "kind": "journal", "key": "goods_receipt:15", "entry": "receipt",
  "document": {"type": "goods_receipt", "id": 15, "number": "GR-00015", "path": "/receipts/15", "url": "https://…/receipts/15"},
  "date": "2026-12-16", "currency": "USD",
  "premises": {"id": 1, "name": "Main Warehouse"},
  "party": {"type": "supplier", "ref": "supplier:4", "id": 4, "name": "U.S. Foods"},
  "reference": "PO-00009", "delivery_note": null,
  "description": "Receipt GR-00015 from U.S. Foods (PO-00009)",
  "lines": [
    {"role": "inventory_raw_materials", "debit": "125.00", "credit": "0.00", "memo": "9001 Flavor, 250 mL, lot L-00041",
     "item": {"id": 36, "code": "9001", "name": "Flavor", "class": "flv"}, "lot": {"id": 41, "number": "L-00041"},
     "quantity": "250.0000", "unit": "mL", "unit_cost": "0.500000"},
    {"role": "goods_received_not_invoiced", "debit": "0.00", "credit": "125.00", "memo": "Receipt GR-00015 from U.S. Foods"}
  ],
  "total": "125.00"
}
```

`date` is the accounting date (the receipt's day in the client's time zone). `premises` is what a connector maps to a
ledger's subsidiary, location, department or class. Amounts are strings with two decimals.

### A party event's payload

```json
{"version": 1, "kind": "party", "key": "supplier:4:v2", "currency": "USD",
 "party": {"type": "supplier", "ledger_record": "vendor", "ref": "supplier:4", "id": 4, "name": "U.S. Foods",
           "category": "vendor", "contact_name": null, "email": null, "phone": null, "address": null,
           "active": true, "deleted": false}}
```

`ref` is the party's name to every ledger (its external id there). A connector applies a party's events in order; only
the newest matters.

## The API

A bearer token is the only way in (`Authorization: Bearer cidacct_…`); JSON both ways; errors are
`{"error": {"code", "message", …}}` with 400, 401, 404, 405, 409 or 422.

| Call | Answers |
|---|---|
| `GET /api/v1/accounting/whoami` | the client, the currency, the time zone, the payload version, the outbox's counts by status |
| `GET /api/v1/accounting/roles` | every role (type, suggested account number, whether any event has used it) and each item class's inventory role — what a connector's account mapping must cover |
| `GET /api/v1/accounting/events?status=pending&kind=&after=<id>&limit=` | events oldest first; `next_after` when there are more |
| `GET /api/v1/accounting/events/{id}` | one event with its delivery state |
| `POST …/events/{id}/delivered` `{ledger, record_id, record_type?, url?}` | the ledger has it. Saying so again with the same record is harmless; a different record is a 409 |
| `POST …/events/{id}/failed` `{error, final?}` | an attempt failed: the error and the count are kept and it stays pending; `final` marks it `failed` until someone decides |
| `POST …/events/{id}/requeue` `{note?}` | a failed or skipped event is pending again |
| `POST …/events/{id}/skip` `{reason}` | decided not to send |

A connector works the pending events in id order: a party's event always precedes the first document that names it.
Final failures, skips and requeues are in the activity log (source `api`).

## Until the connector exists

`app/gl.php` still sends suppliers and customers straight to the MaluOS General Ledger when `GL_API_URL` is set. That
direct call is what the MaluOS connector replaces; it is removed when the connector is in place (both use the same
`supplier:<id>` / `customer:<id>` reference, so nothing is made twice).
