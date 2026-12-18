# 22 — Journal entries Cidery sends to the General Ledger

The standard journal entry each step of the process generates, for the interface to the General Ledger
(`maludb/maludb-os-gl`, installed at `/srv/apps/gl`) or whatever ledger the company keeps. This is the agreed list. How the
entries leave Cidery — as events against account roles, not these account numbers — is `docs/23-accounting-outbox.md`;
the receipt's entry is built, the rest are not.

## Decisions (the owner, 2026-12-17)

1. **Accrue at receipt.** A posted receipt puts the goods in inventory and credits *Goods received not invoiced*;
   the supplier's bill, entered in the General Ledger, clears that account to Accounts payable.
2. **Inventory is split** into raw materials, packaging materials, juice, work in process and finished goods (the
   General Ledger's single `1400 Inventory` becomes their parent).
3. **One journal per document.** Each posted Cidery document produces one journal entry carrying the document's
   number (`GR-00003`, `TR-00012`, …) as its source; reversing the document reverses that entry.

Not yet decided, and assumed below: **excise is an expense when tax is determined at removal** (not part of product
cost).

## Accounts

Codes are proposals in the General Ledger's numbering; the first column says whether the account exists there today.

| | Code | Account | Type |
|---|---|---|---|
| exists | 1200 | Accounts receivable | asset |
| exists | 1400 | Inventory (parent of the five below) | asset |
| new | 1410 | Raw materials inventory | asset |
| new | 1420 | Packaging materials inventory | asset |
| new | 1430 | Juice inventory | asset |
| new | 1440 | Work in process | asset |
| new | 1450 | Finished goods inventory | asset |
| exists | 2000 | Accounts payable | liability |
| new | 2050 | Goods received not invoiced | liability |
| new | 2150 | Excise tax payable | liability |
| new | 3050 | Opening balance equity | equity |
| exists | 4000 | Sales revenue | income |
| exists | 5000 | Cost of goods sold | expense |
| new | 5100 | Purchase price variance | expense (cogs) |
| new | 5200 | Overhead applied (contra to the overhead expenses) | expense (cogs) |
| new | 5300 | Production loss | expense (cogs) |
| new | 5400 | Inventory adjustments | expense (cogs) |
| new | 5500 | Inventory loss (breakage, destruction, expiry) | expense (cogs) |
| new | 6450 | Samples and promotional | expense |
| new | 6700 | Excise tax | expense |

Which inventory account an item belongs to follows its item class: fruit, additive, yeast, flavor, coloring,
preservative, sweetener, consumable → 1410; packaging, can lids, returnable asset → 1420; juice, intermediate → 1430;
finished good → 1450. A class added later needs its account chosen (a column on the item class).

## Entries by step

Amounts are at the lot's cost (`lots.unit_cost_base` × quantity) unless stated.

### Purchasing and receiving

| Step (Cidery document) | Debit | Credit | Amount |
|---|---|---|---|
| Purchase order entered, approved, closed short | — | — | none (a commitment) |
| Receipt posted (`GR-`) | 1410 / 1420 / 1430 by item class | 2050 Goods received not invoiced | received quantity × receipt cost |
| Supplier bill (entered in the General Ledger) | 2050 | 2000 Accounts payable | billed amount |
| Bill price ≠ receipt cost (General Ledger) | 5100 Purchase price variance | 2050 | the difference |
| Lot released, held, rejected, quarantined | — | — | none |
| Putaway; transfer between locations or into a tank (`TR-`) | — | — | none (same tax state, same value) |

### Production

| Step | Debit | Credit | Amount |
|---|---|---|---|
| Press run posted | 1430 Juice | 1410 Raw materials (fruit) | fruit lots consumed; pomace carries no cost |
| Batch pitched | 1440 Work in process | 1430 Juice; 1410 (yeast) | lots consumed |
| Addition to a batch | 1440 | 1410 (or 1430 for base juice) | lots consumed |
| Overhead applied (at pitch) | 1440 | 5200 Overhead applied | starting litres × the premises' overhead rate |
| Expected stage loss (lees, racking, filtration, evaporation) | — | — | none; the cost stays in the remaining volume |
| Loss needing approval; batch dumped | 5300 Production loss | 1440 | cost of the lost volume |
| Blend, split, vessel-to-vessel move | 1440 (receiving batch) | 1440 (giving batch) | cost follows volume; nets to zero |
| Packaging run posted | 1450 Finished goods | 1440; 1420 Packaging | batch cost of the volume packaged + packaging consumed |
| Packaging line loss | 5300 | 1440 | cost of the lost volume |
| Batch released by quality | — | — | none |

### Sales and removals

| Step | Debit | Credit | Amount |
|---|---|---|---|
| Customer order entered or confirmed; pick | — | — | none |
| Removal, tax-paid sale | 5000 Cost of goods sold | 1450 | units × finished lot cost |
| — its excise | 6700 Excise tax | 2150 Excise tax payable | the removal's `tax_amount` |
| Customer invoice (General Ledger) | 1200 Accounts receivable | 4000 Sales revenue; 2100 Sales tax payable | invoice total |
| Removal, taproom or in-bond transfer | 1450 | 1450 | none unless tax is determined, then the excise entry |
| Removal, export | 5000 | 1450 | at cost; no excise |
| Removal, samples and testing; family use | 6450 Samples and promotional | 1450 | at cost |
| Removal, breakage; destroyed | 5500 Inventory loss | 1450 | at cost |
| Return from customer | 1450 | 5000 | at original cost; excise reversed (2150 / 6700) if tax was paid; the credit note is the General Ledger's |

### Adjustments

| Step | Debit | Credit | Amount |
|---|---|---|---|
| Adjustment or count correction, down | 5400 Inventory adjustments (5500 for damage, expiry, spill, breakage reasons) | the item's inventory account | quantity × lot cost |
| Adjustment or count correction, up | the item's inventory account | 5400 | quantity × lot cost |
| Opening balance (reason OPENING) | the item's inventory account | 3050 Opening balance equity | quantity × lot cost |
| Reversal of any posted document | | | the original entry mirrored, linked to it |

### Stays in the General Ledger

Supplier payments, customer receipts, the excise payment to TTB (debit 2150, credit bank) and payroll are the General
Ledger's own documents; Cidery sends nothing for them.

## What the interface needs that does not exist yet

- **The General Ledger has no door for another application.** Its only API path is the health check; a journal is
  posted by a signed-in person or its own agents. Its design names "Cidery's daily sales" as a future source import
  that becomes a draft journal, and inventory valuation as a later extension.
- **Work in process is calculated, not kept.** A batch's cost is worked out by a report view (`app.v_batch_costs`:
  materials, packaging at standard cost, overhead by rate). The entries above for pitch, additions, losses and
  packaging need the amount fixed at the moment each document posts.
- **Packaging materials are costed at standard** in that view, while the ledger holds lot costs; the packaging-run
  entry must pick one (lot cost is consistent with everything else).
- **Cidery has no supplier bill or customer invoice.** The bill must be matched to its receipt in the General Ledger
  for the 2050 account to clear.
