# 24 — Every journal entry the Cidery makes

The complete list of journal entries the Cidery application writes for the company's books, one row per entry.
`docs/22-gl-journal-entries.md` records the decisions behind them; `docs/23-accounting-outbox.md` is how they leave
(as immutable events against account *roles*, delivered to whatever ledger the company keeps by the accounting agent,
`maludb/maludb-os-cidery-accounting-agent`).

## How to read it

- **One journal per posted document.** Each entry carries its document's number and is sent once. Where a document
  has more than one row below (a pitch with overhead, a sale with excise), the rows are lines of the same journal.
- **Accounts are roles.** The Cidery names a role; the account number shown is the suggestion the mapping starts
  from. The accountant approves the real account for each role in the ledger.
- **Inventory** means the inventory role of the item's class: raw materials (1410), packaging (1420), juice (1430) or
  finished goods (1450) — the "Carried in" field on the item class.
- **Amounts** are quantity × the lot's cost (`lots.unit_cost_base`) unless the row says otherwise.
- **Built** says whether the Cidery writes the entry today. Only the receipt is built; the rest are agreed and
  still to be written.

## The roles

| Role | Suggested account | Type |
|---|---|---|
| `accounts_receivable` | 1200 Accounts receivable | asset |
| `inventory_raw_materials` | 1410 Raw materials inventory | asset |
| `inventory_packaging` | 1420 Packaging materials inventory | asset |
| `inventory_juice` | 1430 Juice inventory | asset |
| `work_in_process` | 1440 Work in process | asset |
| `inventory_finished_goods` | 1450 Finished goods inventory | asset |
| `accounts_payable` | 2000 Accounts payable | liability |
| `goods_received_not_invoiced` | 2050 Goods received not invoiced | liability |
| `excise_tax_payable` | 2150 Excise tax payable | liability |
| `opening_balance_equity` | 3050 Opening balance equity | equity |
| `sales_revenue` | 4000 Sales revenue | income |
| `cost_of_goods_sold` | 5000 Cost of goods sold | expense |
| `purchase_price_variance` | 5100 Purchase price variance | expense |
| `overhead_applied` | 5200 Overhead applied | expense |
| `production_loss` | 5300 Production loss | expense |
| `inventory_adjustments` | 5400 Inventory adjustments | expense |
| `inventory_loss` | 5500 Inventory loss | expense |
| `samples_and_promotional` | 6450 Samples and promotional | expense |
| `excise_tax` | 6700 Excise tax | expense |

## The entries

### Receiving

| # | When | Debit | Credit | Amount | Built |
|---|---|---|---|---|---|
| 1 | A receipt is posted (`GR-`) | Inventory, one line per receipt line | `goods_received_not_invoiced` (2050) | received quantity × receipt cost, plus the line's share of the order's shipping (`db/041`) | **yes** — event `goods_receipt:<id>` |

### Production

| # | When | Debit | Credit | Amount | Built |
|---|---|---|---|---|---|
| 2 | A press run is posted | `inventory_juice` (1430) | `inventory_raw_materials` (1410) | cost of the fruit lots consumed; pomace carries no cost | no |
| 3 | A batch is pitched | `work_in_process` (1440) | `inventory_juice` (1430) for the juice; `inventory_raw_materials` (1410) for the yeast | cost of the lots consumed | no |
| 4 | — overhead, on the same journal | `work_in_process` (1440) | `overhead_applied` (5200) | starting litres × the premises' overhead rate | no |
| 5 | An addition is made to a batch | `work_in_process` (1440) | `inventory_raw_materials` (1410), or `inventory_juice` (1430) for base juice | cost of the lots consumed | no |
| 6 | A loss that needs approval is posted, or a batch is dumped | `production_loss` (5300) | `work_in_process` (1440) | cost of the volume lost | no |
| 7 | A batch is blended, split, or moved between vessels | `work_in_process` (1440), receiving batch | `work_in_process` (1440), giving batch | cost follows the volume; nets to zero in the account | no |
| 8 | A packaging run is posted | `inventory_finished_goods` (1450) | `work_in_process` (1440) for the cider; `inventory_packaging` (1420) for the materials | batch cost of the volume packaged + cost of the packaging lots consumed | no |
| 9 | — line loss, on the same journal | `production_loss` (5300) | `work_in_process` (1440) | cost of the volume lost on the line | no |

### Removals

| # | When | Debit | Credit | Amount | Built |
|---|---|---|---|---|---|
| 10 | Removal: tax-paid sale | `cost_of_goods_sold` (5000) | `inventory_finished_goods` (1450) | units × the finished lot's cost | no |
| 11 | — its excise, on the same journal | `excise_tax` (6700) | `excise_tax_payable` (2150) | the removal's tax amount | no |
| 12 | Removal: taproom or in-bond transfer where tax is determined | `excise_tax` (6700) | `excise_tax_payable` (2150) | the removal's tax amount (the stock itself does not change value) | no |
| 13 | Removal: export | `cost_of_goods_sold` (5000) | `inventory_finished_goods` (1450) | at cost; no excise | no |
| 14 | Removal: samples, testing, family use | `samples_and_promotional` (6450) | `inventory_finished_goods` (1450) | at cost | no |
| 15 | Removal: breakage, destroyed | `inventory_loss` (5500) | `inventory_finished_goods` (1450) | at cost | no |
| 16 | A return from a customer | `inventory_finished_goods` (1450) | `cost_of_goods_sold` (5000) | at the original cost | no |
| 17 | — its excise, when tax had been paid | `excise_tax_payable` (2150) | `excise_tax` (6700) | the original tax amount | no |

### Adjustments

| # | When | Debit | Credit | Amount | Built |
|---|---|---|---|---|---|
| 18 | An adjustment or count correction, down | `inventory_adjustments` (5400); `inventory_loss` (5500) when the reason is damage, expiry, spill or breakage | Inventory | quantity × lot cost | no |
| 19 | An adjustment or count correction, up | Inventory | `inventory_adjustments` (5400) | quantity × lot cost | no |
| 20 | An opening balance (reason OPENING) | Inventory | `opening_balance_equity` (3050) | quantity × lot cost | no |

### Reversals

| # | When | Debit | Credit | Amount | Built |
|---|---|---|---|---|---|
| 21 | Any posted document above is reversed | the original's credits | the original's debits | the original's amounts | no — event `<original key>:reversal`, linked to the original |

## What makes no entry

| Step | Why |
|---|---|
| A purchase order entered, approved or closed short | a commitment, not a transaction |
| A lot released, held, rejected or quarantined | no change in value |
| Putaway; a transfer between locations or into a tank (`TR-`) | the same goods at the same value |
| An expected stage loss (lees, racking, filtration, evaporation) | the cost stays in the remaining volume |
| A batch released by quality | no change in value |
| A customer order entered or confirmed; a pick | nothing has left yet |
| A receipt worth nothing (zero cost) | there is no amount to post |

## Entries the ledger makes itself

The Cidery sends nothing for these; they are entered in the ledger and touch the same accounts.

| Entry | Debit | Credit |
|---|---|---|
| The supplier's bill, matched to its receipt | 2050 Goods received not invoiced | 2000 Accounts payable |
| The bill's price differs from the receipt's cost | 5100 Purchase price variance | 2050 Goods received not invoiced |
| The customer's invoice | 1200 Accounts receivable | 4000 Sales revenue; sales tax payable |
| A supplier payment, a customer receipt, the excise payment (debit 2150), payroll | — | — |

The first and third of these are no longer typed in twice: the Cidery sends each as a **draft** for the ledger's
people to approve or issue (`docs/23-accounting-outbox.md`) — the bill when a receipt is posted, its lines on
`goods_received_not_invoiced` for what the receipt accrued; the invoice when a shipment against a priced customer order
is posted, its lines on `sales_revenue`. A draft posts nothing until it is approved or issued in the ledger.

The roles `accounts_receivable`, `accounts_payable` and `purchase_price_variance` name accounts the ledger posts to
itself when it does; no entry the Cidery writes uses them.

## Still open

- **Excise** is treated as an expense when tax is determined at removal (entries 11, 12, 17). The owner has not
  confirmed this; the alternative is to carry it in product cost.
- **Work in process is calculated, not kept.** A batch's cost comes from a report view today; entries 3–9 need the
  amount fixed when each document posts.
- **Packaging materials** are costed at standard in that view while the lots carry actual cost; entry 8 is written
  here at lot cost, consistent with the rest.
