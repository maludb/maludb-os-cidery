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
3. **Journals, bills and invoices only.** A connector posts journal entries, vendors, customers, bills and invoices —
   never a ledger's own inventory documents (a NetSuite item receipt, say). Cidery is the only system that holds stock.
4. **Bills and invoices arrive as drafts** (the owner, 2026-12-19): nobody types a supplier's bill or a customer's
   invoice twice, and nothing is approved, issued or posted in the ledger without its own people. A posted receipt
   writes the draft bill; a posted shipment against a priced customer order writes the draft invoice (db/039).

## What is built (db/038, db/039, `app/accounting.php`, `app/accounting_api.php`)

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
| Proof | `scripts/prove-accounting-outbox.sh`, `scripts/prove-accounting-documents.sh` (a scratch checkout, a `*_prove*` database) |

### Events written today

| Event | Key | Written by |
|---|---|---|
| A supplier or customer as it now stands (`kind: party`) | `supplier:12:v3`, `customer:7:v1` | triggers on `app.suppliers` / `app.customers` — every writer is covered; a change the ledger does not keep (notes) writes nothing; a deletion writes a last event, inactive and deleted |
| A posted receipt (`kind: journal`, `entry: receipt`) | `goods_receipt:15` | `post_receipt()` → `accounting_receipt_event()`, in the posting's transaction. A receipt worth nothing writes none |
| What the supplier is owed for that receipt (`kind: bill`, a draft) | `goods_receipt:15:bill` | `post_receipt()` → `accounting_receipt_bill_event()`, right after the journal: one line per receipt line on the role `goods_received_not_invoiced`, plus a `Shipping` line when the receipt took shipping from its order (`db/041`), for exactly what the journal accrued. Approved in the ledger against the supplier's own invoice, it moves the accrual to accounts payable |
| What a customer owes for a shipment (`kind: invoice`, a draft) | `removal:8:invoice` | `removals_post()` → `accounting_removal_invoice_event()`: a removal out to a customer, tied to order lines that carry a price — one line per order line shipped, units × the order's price, on the role `sales_revenue`. A removal with no order, a free line, a disposal or a customer's return of goods writes none |
| A reversed shipment's invoice taken back (`kind: invoice`, `reverses_event_id`) | `removal:8:invoice:reversal` | the same function, when `reverse_removal()` posts the reversing document. The connector does not remove anything from the ledger: the event is delivered once the ledger's people have deleted or voided the draft (or credited an issued invoice) |

A receipt cannot be reversed in Cidery, so a bill has no reversal. A sale's cost and excise (docs/24, entries 10–11)
are journal entries still to be written; the invoice is only the receivable. Sales tax is not Cidery's: the ledger's
people add it to the draft.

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

### A bill's or an invoice's payload

```json
{
  "version": 1, "kind": "bill", "key": "goods_receipt:15:bill", "draft": true, "clears": "goods_receipt:15",
  "document": {"type": "goods_receipt", "id": 15, "number": "GR-00015", "path": "/receipts/15", "url": "https://…/receipts/15"},
  "date": "2026-12-16", "currency": "USD", "premises": {"id": 1, "name": "Main Warehouse"},
  "party": {"type": "supplier", "ref": "supplier:4", "id": 4, "name": "U.S. Foods"},
  "reference": "PO-00009", "delivery_note": "DN-7781", "description": "Goods received on GR-00015 (PO-00009), delivery note DN-7781",
  "lines": [
    {"role": "goods_received_not_invoiced", "description": "9001 Flavor, lot L-00041", "quantity": "250.0000", "unit": "mL",
     "unit_price": "0.500000", "amount": "125.00", "item": {"id": 36, "code": "9001", "name": "Flavor", "class": "flv"}, "lot": {"id": 41, "number": "L-00041"}}
  ],
  "total": "125.00"
}
```

An invoice is the same shape with `"kind": "invoice"`, a customer for its party, the customer's own order reference
(else the order's number) as `reference`, an `order`, and lines on an income role with a `product`, a `package` and
the `order_line`. The database refuses a document whose party is missing or of the wrong kind, whose line's
quantity × unit price is not its amount to the cent, or whose lines do not add up to its total — `amount` is what a
connector sends; a ledger that cannot hold the quantity and price as given sends the line as 1 × the amount. A bill's
quantity and price are in the unit the supplier sold in when that multiplies out, else in the stock unit.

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
| `GET /api/v1/accounting/events?status=pending&kind=&after=<id>&limit=` | events oldest first; `next_after` when there are more. `kind` is party, journal, bill or invoice |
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
