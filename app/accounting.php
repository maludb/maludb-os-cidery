<?php
declare(strict_types=1);

/**
 * The accounting outbox (db/038, docs/23-accounting-outbox.md).
 *
 * Cidery names no ledger and no account number. What must reach the company's books is written here as an immutable
 * event — in the transaction that changes the record, so a document that posted always has its event and one that
 * rolled back never does. A connector outside Cidery reads the events through /api/v1/accounting/ and posts them to
 * whatever ledger the company keeps.
 *
 * Every writer here is called INSIDE the caller's transaction and answers the new event's id, or null when there was
 * nothing to say (an unchanged party, a document worth nothing). Suppliers and customers need no call: triggers on their
 * tables write the event (app.accounting_party_event).
 */

const ACCOUNTING_PAYLOAD_VERSION = 1;

function accounting_currency(): string
{
    return strtoupper((string) (client_settings()['currency'] ?? 'USD'));
}

/** "12.30" (a numeric(…,2) as PostgreSQL prints it) as whole cents, without a float in between. */
function accounting_cents(string $amount): int
{
    $negative = str_starts_with($amount, '-');
    [$whole, $fraction] = array_pad(explode('.', ltrim($amount, '-'), 2), 2, '');
    $cents = (int) $whole * 100 + (int) substr(str_pad($fraction, 2, '0'), 0, 2);
    return $negative ? -$cents : $cents;
}

function accounting_amount(int $cents): string
{
    return ($cents < 0 ? '-' : '') . intdiv(abs($cents), 100) . '.' . str_pad((string) (abs($cents) % 100), 2, '0', STR_PAD_LEFT);
}

/** One event row. $event: event_key, kind, source_type, source_id, source_number, occurred_on, premises_id, amount, reverses_event_id, payload. */
function accounting_event_insert(PDO $pdo, array $event, ?int $actorId): int
{
    $statement = $pdo->prepare(<<<'SQL'
        INSERT INTO app.accounting_events (event_key, kind, source_type, source_id, source_number, occurred_on, premises_id, currency, amount, reverses_event_id, payload, created_by)
        VALUES (:event_key, :kind, :source_type, :source_id, :source_number, :occurred_on, :premises_id, :currency, :amount, :reverses_event_id, CAST(:payload AS jsonb), :created_by)
        RETURNING id
    SQL);
    $statement->execute([
        'event_key' => $event['event_key'], 'kind' => $event['kind'], 'source_type' => $event['source_type'], 'source_id' => $event['source_id'],
        'source_number' => $event['source_number'] ?? null, 'occurred_on' => $event['occurred_on'], 'premises_id' => $event['premises_id'] ?? null,
        'currency' => $event['payload']['currency'] ?? accounting_currency(), 'amount' => $event['amount'] ?? null,
        'reverses_event_id' => $event['reverses_event_id'] ?? null,
        'payload' => json_encode($event['payload'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 'created_by' => $actorId,
    ]);
    return (int) $statement->fetchColumn();
}

/** The accounting date of a moment: its calendar day where the client is. */
function accounting_date(PDO $pdo, ?string $timestamp = null): string
{
    $statement = $pdo->prepare('SELECT (COALESCE(CAST(:at AS timestamptz), now()) AT TIME ZONE :tz)::date');
    $statement->execute(['at' => $timestamp, 'tz' => (string) (client_settings()['timezone'] ?? config('app.timezone', 'UTC'))]);
    return (string) $statement->fetchColumn();
}

/**
 * A supplier or customer as it now stands (app.accounting_party_event, db/038). The triggers on the two tables already
 * write one whenever a party changes; this is for a caller that must be sure the ledger knows the party before a
 * document that names it. An identical snapshot writes nothing and answers null.
 */
function accounting_party_event(PDO $pdo, string $kind, int $id): ?int
{
    $table = ['supplier' => 'app.suppliers', 'customer' => 'app.customers'][$kind];
    $statement = $pdo->prepare('SELECT app.accounting_party_event(:kind, to_jsonb(p)) FROM ' . $table . ' p WHERE p.id = :id');
    $statement->execute(['kind' => $kind, 'id' => $id]);
    $event = $statement->fetchColumn();
    return $event === false || $event === null ? null : (int) $event;
}

/** A document's place in Cidery, for a person following an entry back from the ledger. */
function accounting_document(string $type, int $id, string $number, string $path): array
{
    return ['type' => $type, 'id' => $id, 'number' => $number, 'path' => $path, 'url' => rtrim((string) config('app.base_url', ''), '/') . $path];
}

/**
 * A posted receipt (docs/22: debit the inventory each line's item class is kept in, credit goods received not invoiced,
 * at received quantity × receipt cost). One journal for the receipt; a receipt worth nothing writes none.
 */
function accounting_receipt_event(PDO $pdo, int $receiptId, ?int $actorId = null): ?int
{
    $tz = (string) (client_settings()['timezone'] ?? config('app.timezone', 'UTC'));
    $head = $pdo->prepare(<<<'SQL'
        SELECT gr.id, gr.number, gr.status, gr.premises_id, p.name AS premises_name, gr.supplier_id, s.name AS supplier_name,
               po.number AS po_number, gr.delivery_note_ref, (gr.received_at AT TIME ZONE :tz)::date AS occurred_on
        FROM app.goods_receipts gr
        JOIN app.suppliers s ON s.id = gr.supplier_id
        JOIN app.premises p ON p.id = gr.premises_id
        LEFT JOIN app.purchase_orders po ON po.id = gr.purchase_order_id
        WHERE gr.id = :id
    SQL);
    $head->execute(['id' => $receiptId, 'tz' => $tz]);
    $receipt = $head->fetch();
    if ($receipt === false || $receipt['status'] !== 'posted') {
        return null;
    }
    $key = 'goods_receipt:' . $receiptId;
    $exists = $pdo->prepare('SELECT id FROM app.accounting_events WHERE event_key = :k');
    $exists->execute(['k' => $key]);
    if ($exists->fetchColumn() !== false) {
        return null;
    }
    $statement = $pdo->prepare(<<<'SQL'
        SELECT l.line_no, l.qty_base, l.unit_cost_base, round(l.qty_base * l.unit_cost_base, 2) + l.shipping_cost AS amount, l.shipping_cost,
               i.id AS item_id, i.code AS item_code, i.name AS item_name, i.item_class, i.base_unit_code, c.inventory_role,
               lot.id AS lot_id, lot.lot_number
        FROM app.goods_receipt_lines l
        JOIN app.items i ON i.id = l.item_id
        JOIN app.item_classes c ON c.code = i.item_class
        LEFT JOIN app.lots lot ON lot.id = l.lot_id
        WHERE l.goods_receipt_id = :id AND l.qty_base > 0
        ORDER BY l.line_no
    SQL);
    $statement->execute(['id' => $receiptId]);
    $lines = [];
    $total = 0;
    foreach ($statement->fetchAll() as $line) {
        $cents = accounting_cents((string) $line['amount']);
        if ($cents <= 0) {
            continue;
        }
        $total += $cents;
        $lines[] = [
            'role' => $line['inventory_role'], 'debit' => accounting_amount($cents), 'credit' => '0.00',
            'memo' => $line['item_code'] . ' ' . $line['item_name'] . ', ' . rtrim(rtrim((string) $line['qty_base'], '0'), '.') . ' ' . $line['base_unit_code']
                . ($line['lot_number'] !== null ? ', lot ' . $line['lot_number'] : '')
                . ((float) $line['shipping_cost'] > 0 ? ', including shipping ' . $line['shipping_cost'] : ''),
            'item' => ['id' => (int) $line['item_id'], 'code' => $line['item_code'], 'name' => $line['item_name'], 'class' => $line['item_class']],
            'lot' => $line['lot_id'] === null ? null : ['id' => (int) $line['lot_id'], 'number' => $line['lot_number']],
            'quantity' => (string) $line['qty_base'], 'unit' => $line['base_unit_code'], 'unit_cost' => (string) $line['unit_cost_base'],
            'shipping' => (string) $line['shipping_cost'],
        ];
    }
    if ($lines === []) {
        return null;
    }
    $lines[] = ['role' => 'goods_received_not_invoiced', 'debit' => '0.00', 'credit' => accounting_amount($total), 'memo' => 'Receipt ' . $receipt['number'] . ' from ' . $receipt['supplier_name']];
    accounting_party_event($pdo, 'supplier', (int) $receipt['supplier_id']);      // the ledger knows the supplier before it sees the receipt
    return accounting_event_insert($pdo, [
        'event_key' => $key, 'kind' => 'journal', 'source_type' => 'goods_receipt', 'source_id' => $receiptId, 'source_number' => $receipt['number'],
        'occurred_on' => $receipt['occurred_on'], 'premises_id' => (int) $receipt['premises_id'], 'amount' => accounting_amount($total),
        'payload' => [
            'version' => ACCOUNTING_PAYLOAD_VERSION, 'kind' => 'journal', 'key' => $key, 'entry' => 'receipt',
            'document' => accounting_document('goods_receipt', $receiptId, (string) $receipt['number'], '/receipts/' . $receiptId),
            'date' => $receipt['occurred_on'], 'currency' => accounting_currency(),
            'premises' => ['id' => (int) $receipt['premises_id'], 'name' => $receipt['premises_name']],
            'party' => ['type' => 'supplier', 'ref' => 'supplier:' . $receipt['supplier_id'], 'id' => (int) $receipt['supplier_id'], 'name' => $receipt['supplier_name']],
            'reference' => $receipt['po_number'], 'delivery_note' => $receipt['delivery_note_ref'],
            'description' => 'Receipt ' . $receipt['number'] . ' from ' . $receipt['supplier_name'] . ($receipt['po_number'] !== null ? ' (' . $receipt['po_number'] . ')' : ''),
            'lines' => $lines, 'total' => accounting_amount($total),
        ],
    ], $actorId);
}

/**
 * What the supplier is owed for a posted receipt: the ledger's DRAFT vendor bill (db/039), one line per receipt line,
 * each clearing the accrual the receipt's journal made (role goods_received_not_invoiced) for the same amount. A person
 * in the ledger approves it against the supplier's own invoice. Quantity and price are in the unit the supplier sold in
 * when that multiplies out to the line's amount to the cent; otherwise in the stock unit (which always does).
 */
function accounting_receipt_bill_event(PDO $pdo, int $receiptId, ?int $actorId = null): ?int
{
    $tz = (string) (client_settings()['timezone'] ?? config('app.timezone', 'UTC'));
    $head = $pdo->prepare(<<<'SQL'
        SELECT gr.id, gr.number, gr.status, gr.premises_id, p.name AS premises_name, gr.supplier_id, s.name AS supplier_name,
               po.number AS po_number, gr.shipping_cost, gr.delivery_note_ref, (gr.received_at AT TIME ZONE :tz)::date AS occurred_on
        FROM app.goods_receipts gr
        JOIN app.suppliers s ON s.id = gr.supplier_id
        JOIN app.premises p ON p.id = gr.premises_id
        LEFT JOIN app.purchase_orders po ON po.id = gr.purchase_order_id
        WHERE gr.id = :id
    SQL);
    $head->execute(['id' => $receiptId, 'tz' => $tz]);
    $receipt = $head->fetch();
    if ($receipt === false || $receipt['status'] !== 'posted') {
        return null;
    }
    $key = 'goods_receipt:' . $receiptId . ':bill';
    if (accounting_event_id($pdo, $key) !== null) {
        return null;
    }
    $statement = $pdo->prepare(<<<'SQL'
        SELECT l.line_no, round(l.qty_base * l.unit_cost_base, 2) AS amount, l.qty_base, l.unit_cost_base, i.base_unit_code,
               l.qty_received, l.purchase_unit_code, round(l.unit_cost_base * l.to_base_factor, 6) AS purchase_price,
               round(l.qty_received * round(l.unit_cost_base * l.to_base_factor, 6), 2) = round(l.qty_base * l.unit_cost_base, 2) AS as_bought,
               i.id AS item_id, i.code AS item_code, i.name AS item_name, i.item_class, lot.id AS lot_id, lot.lot_number, l.supplier_lot_number
        FROM app.goods_receipt_lines l
        JOIN app.items i ON i.id = l.item_id
        LEFT JOIN app.lots lot ON lot.id = l.lot_id
        WHERE l.goods_receipt_id = :id AND l.qty_base > 0
        ORDER BY l.line_no
    SQL);
    $statement->execute(['id' => $receiptId]);
    $lines = [];
    $total = 0;
    foreach ($statement->fetchAll() as $line) {
        $cents = accounting_cents((string) $line['amount']);
        if ($cents <= 0) {
            continue;
        }
        $total += $cents;
        $bought = (bool) $line['as_bought'];
        $lines[] = [
            'role' => 'goods_received_not_invoiced',
            'description' => $line['item_code'] . ' ' . $line['item_name'] . ($line['lot_number'] !== null ? ', lot ' . $line['lot_number'] : '')
                . (trim((string) $line['supplier_lot_number']) !== '' ? ' (supplier lot ' . trim((string) $line['supplier_lot_number']) . ')' : ''),
            'quantity' => (string) ($bought ? $line['qty_received'] : $line['qty_base']), 'unit' => $bought ? $line['purchase_unit_code'] : $line['base_unit_code'],
            'unit_price' => (string) ($bought ? $line['purchase_price'] : $line['unit_cost_base']), 'amount' => accounting_amount($cents),
            'item' => ['id' => (int) $line['item_id'], 'code' => $line['item_code'], 'name' => $line['item_name'], 'class' => $line['item_class']],
            'lot' => $line['lot_id'] === null ? null : ['id' => (int) $line['lot_id'], 'number' => $line['lot_number']],
        ];
    }
    if ($lines === []) {
        return null;
    }
    // The order's shipping this receipt took into its lots (db/041) was accrued with them; the bill clears it on a line of its own.
    $shippingCents = accounting_cents((string) $receipt['shipping_cost']);
    if ($shippingCents > 0) {
        $total += $shippingCents;
        $lines[] = [
            'role' => 'goods_received_not_invoiced', 'description' => 'Shipping' . ($receipt['po_number'] !== null ? ' on ' . $receipt['po_number'] : ''),
            'quantity' => '1', 'unit' => 'unit', 'unit_price' => accounting_amount($shippingCents), 'amount' => accounting_amount($shippingCents), 'item' => null, 'lot' => null,
        ];
    }
    accounting_party_event($pdo, 'supplier', (int) $receipt['supplier_id']);
    return accounting_event_insert($pdo, [
        'event_key' => $key, 'kind' => 'bill', 'source_type' => 'goods_receipt', 'source_id' => $receiptId, 'source_number' => $receipt['number'],
        'occurred_on' => $receipt['occurred_on'], 'premises_id' => (int) $receipt['premises_id'], 'amount' => accounting_amount($total),
        'payload' => [
            'version' => ACCOUNTING_PAYLOAD_VERSION, 'kind' => 'bill', 'key' => $key, 'draft' => true, 'clears' => 'goods_receipt:' . $receiptId,
            'document' => accounting_document('goods_receipt', $receiptId, (string) $receipt['number'], '/receipts/' . $receiptId),
            'date' => $receipt['occurred_on'], 'currency' => accounting_currency(),
            'premises' => ['id' => (int) $receipt['premises_id'], 'name' => $receipt['premises_name']],
            'party' => ['type' => 'supplier', 'ref' => 'supplier:' . $receipt['supplier_id'], 'id' => (int) $receipt['supplier_id'], 'name' => $receipt['supplier_name']],
            'reference' => $receipt['po_number'], 'delivery_note' => $receipt['delivery_note_ref'],
            'description' => 'Goods received on ' . $receipt['number'] . ($receipt['po_number'] !== null ? ' (' . $receipt['po_number'] . ')' : '')
                . ($receipt['delivery_note_ref'] !== null && trim((string) $receipt['delivery_note_ref']) !== '' ? ', delivery note ' . trim((string) $receipt['delivery_note_ref']) : ''),
            'lines' => $lines, 'total' => accounting_amount($total),
        ],
    ], $actorId);
}

/**
 * What a customer owes for a posted shipment against their order: the ledger's DRAFT invoice (db/039), one line per
 * order line shipped, units × the order's price, to the income role. A person in the ledger issues it. Only a removal
 * out to a customer, tied to order lines that carry a price, makes one — a removal with no order has no price to charge.
 * $reversalOf is the removal this one reverses (removals_post): when that one made an invoice, this writes the event
 * that takes it back (the ledger's draft is voided there, or an issued invoice credited — by a person).
 */
function accounting_removal_invoice_event(PDO $pdo, int $removalId, ?int $actorId = null, ?array $reversalOf = null): ?int
{
    $tz = (string) (client_settings()['timezone'] ?? config('app.timezone', 'UTC'));
    $head = $pdo->prepare(<<<'SQL'
        SELECT r.id, r.number, r.status, r.direction, r.destination_kind, r.premises_id, p.name AS premises_name, r.customer_id, c.name AS customer_name,
               r.reference, r.sales_order_id, so.number AS order_number, so.customer_reference, (r.removed_at AT TIME ZONE :tz)::date AS occurred_on
        FROM app.removals r
        JOIN app.premises p ON p.id = r.premises_id
        LEFT JOIN app.customers c ON c.id = r.customer_id
        LEFT JOIN app.sales_orders so ON so.id = r.sales_order_id
        WHERE r.id = :id
    SQL);
    $head->execute(['id' => $removalId, 'tz' => $tz]);
    $removal = $head->fetch();
    if ($removal === false || !in_array($removal['status'], ['posted', 'reversed'], true)) {
        return null;
    }
    if ($removal['direction'] !== 'out') {
        if ($reversalOf === null) {
            return null;                                     // a customer's return of goods: the credit note is the ledger's
        }
        $originalKey = 'removal:' . (int) $reversalOf['id'] . ':invoice';
        $original = $pdo->prepare('SELECT id, payload FROM app.accounting_events WHERE event_key = :k');
        $original->execute(['k' => $originalKey]);
        $was = $original->fetch();
        $key = $originalKey . ':reversal';
        if ($was === false || accounting_event_id($pdo, $key) !== null) {
            return null;
        }
        $payload = json_decode((string) $was['payload'], true);
        return accounting_event_insert($pdo, [
            'event_key' => $key, 'kind' => 'invoice', 'source_type' => 'removal', 'source_id' => $removalId, 'source_number' => $removal['number'],
            'occurred_on' => $removal['occurred_on'], 'premises_id' => (int) $removal['premises_id'], 'amount' => $payload['total'], 'reverses_event_id' => (int) $was['id'],
            'payload' => ['key' => $key, 'reverses' => $originalKey, 'date' => $removal['occurred_on'],
                'document' => accounting_document('removal', $removalId, (string) $removal['number'], '/removals/' . $removalId),
                'description' => $removal['number'] . ' reverses ' . $reversalOf['number'] . ': its invoice is no longer owed'] + $payload,
        ], $actorId);
    }
    if ($removal['customer_id'] === null || $removal['sales_order_id'] === null) {
        return null;
    }
    $key = 'removal:' . $removalId . ':invoice';
    if (accounting_event_id($pdo, $key) !== null) {
        return null;
    }
    $statement = $pdo->prepare(<<<'SQL'
        SELECT sol.id AS order_line_id, sol.line_no, sol.unit_price, sum(rl.units) AS units, round(sum(rl.units) * sol.unit_price, 2) AS amount,
               pc.id AS package_id, pc.name AS package_name, pr.id AS product_id, pr.code AS product_code, pr.name AS product_name,
               string_agg(DISTINCT lot.lot_number, ', ' ORDER BY lot.lot_number) AS lots
        FROM app.removal_lines rl
        JOIN app.sales_order_lines sol ON sol.id = rl.sales_order_line_id
        JOIN app.packaging_configurations pc ON pc.id = sol.packaging_configuration_id
        JOIN app.products pr ON pr.id = pc.product_id
        JOIN app.lots lot ON lot.id = rl.lot_id
        WHERE rl.removal_id = :id AND sol.sales_order_id = :order AND sol.unit_price > 0
        GROUP BY sol.id, sol.line_no, sol.unit_price, pc.id, pc.name, pr.id, pr.code, pr.name
        ORDER BY sol.line_no, sol.id
    SQL);
    $statement->execute(['id' => $removalId, 'order' => (int) $removal['sales_order_id']]);
    $lines = [];
    $total = 0;
    foreach ($statement->fetchAll() as $line) {
        $cents = accounting_cents((string) $line['amount']);
        if ($cents <= 0) {
            continue;
        }
        $total += $cents;
        $lines[] = [
            'role' => 'sales_revenue', 'description' => $line['product_name'] . ', ' . $line['package_name'] . ($line['lots'] !== null ? ' (lot ' . $line['lots'] . ')' : ''),
            'quantity' => (string) (int) $line['units'], 'unit' => 'unit', 'unit_price' => (string) $line['unit_price'], 'amount' => accounting_amount($cents),
            'product' => ['id' => (int) $line['product_id'], 'code' => $line['product_code'], 'name' => $line['product_name']],
            'package' => ['id' => (int) $line['package_id'], 'name' => $line['package_name']], 'order_line' => (int) $line['line_no'],
        ];
    }
    if ($lines === []) {
        return null;
    }
    accounting_party_event($pdo, 'customer', (int) $removal['customer_id']);
    return accounting_event_insert($pdo, [
        'event_key' => $key, 'kind' => 'invoice', 'source_type' => 'removal', 'source_id' => $removalId, 'source_number' => $removal['number'],
        'occurred_on' => $removal['occurred_on'], 'premises_id' => (int) $removal['premises_id'], 'amount' => accounting_amount($total),
        'payload' => [
            'version' => ACCOUNTING_PAYLOAD_VERSION, 'kind' => 'invoice', 'key' => $key, 'draft' => true,
            'document' => accounting_document('removal', $removalId, (string) $removal['number'], '/removals/' . $removalId),
            'date' => $removal['occurred_on'], 'currency' => accounting_currency(),
            'premises' => ['id' => (int) $removal['premises_id'], 'name' => $removal['premises_name']],
            'party' => ['type' => 'customer', 'ref' => 'customer:' . $removal['customer_id'], 'id' => (int) $removal['customer_id'], 'name' => $removal['customer_name']],
            'reference' => trim((string) $removal['customer_reference']) !== '' ? trim((string) $removal['customer_reference']) : $removal['order_number'],
            'order' => ['id' => (int) $removal['sales_order_id'], 'number' => $removal['order_number'], 'path' => '/orders/' . $removal['sales_order_id']],
            'description' => 'Shipped on ' . $removal['number'] . ' against order ' . $removal['order_number'],
            'lines' => $lines, 'total' => accounting_amount($total),
        ],
    ], $actorId);
}

/** The id of the event with this key, or null. */
function accounting_event_id(PDO $pdo, string $key): ?int
{
    $statement = $pdo->prepare('SELECT id FROM app.accounting_events WHERE event_key = :k');
    $statement->execute(['k' => $key]);
    $id = $statement->fetchColumn();
    return $id === false ? null : (int) $id;
}

// ---- reading the outbox (the API and the scripts) -----------------------------------------------------------------

const ACCOUNTING_EVENT_SELECT = <<<'SQL'
    SELECT e.id, e.event_key, e.kind, e.source_type, e.source_id, e.source_number, e.occurred_on, e.premises_id, e.currency, e.amount,
           e.reverses_event_id, e.payload, e.created_at,
           d.status, d.attempts, d.last_attempt_at, d.last_error, d.ledger, d.ledger_record_type, d.ledger_record_id, d.ledger_url, d.delivered_at, d.note
    FROM app.accounting_events e JOIN app.accounting_event_deliveries d ON d.event_id = e.id
SQL;

/** An event as the API answers it. */
function accounting_event_shape(array $row): array
{
    return [
        'id' => (int) $row['id'], 'key' => $row['event_key'], 'kind' => $row['kind'],
        'source' => ['type' => $row['source_type'], 'id' => (int) $row['source_id'], 'number' => $row['source_number']],
        'date' => $row['occurred_on'], 'currency' => $row['currency'], 'amount' => $row['amount'],
        'reverses_event_id' => $row['reverses_event_id'] === null ? null : (int) $row['reverses_event_id'],
        'created_at' => $row['created_at'],
        'delivery' => [
            'status' => $row['status'], 'attempts' => (int) $row['attempts'], 'last_attempt_at' => $row['last_attempt_at'], 'last_error' => $row['last_error'],
            'ledger' => $row['ledger'], 'record_type' => $row['ledger_record_type'], 'record_id' => $row['ledger_record_id'], 'url' => $row['ledger_url'],
            'delivered_at' => $row['delivered_at'], 'note' => $row['note'],
        ],
        'payload' => json_decode((string) $row['payload'], true),
    ];
}

function find_accounting_event(PDO $pdo, int $id, bool $forUpdate = false): ?array
{
    $statement = $pdo->prepare(ACCOUNTING_EVENT_SELECT . ' WHERE e.id = :id' . ($forUpdate ? ' FOR UPDATE OF d' : ''));
    $statement->execute(['id' => $id]);
    $row = $statement->fetch();
    return $row === false ? null : $row;
}

/** Events in the order they happened (id), after $after, optionally of one status and kind. */
function find_accounting_events(PDO $pdo, ?string $status, ?string $kind, int $after, int $limit): array
{
    $where = ['e.id > :after'];
    $params = ['after' => $after];
    if ($status !== null) { $where[] = 'd.status = :status'; $params['status'] = $status; }
    if ($kind !== null) { $where[] = 'e.kind = :kind'; $params['kind'] = $kind; }
    $statement = $pdo->prepare(ACCOUNTING_EVENT_SELECT . ' WHERE ' . implode(' AND ', $where) . ' ORDER BY e.id LIMIT ' . max(1, min(500, $limit)));
    $statement->execute($params);
    return $statement->fetchAll();
}

/** How the outbox stands: counts by status and the oldest event still waiting. */
function accounting_outbox_summary(PDO $pdo): array
{
    $counts = ['pending' => 0, 'delivered' => 0, 'failed' => 0, 'skipped' => 0];
    foreach ($pdo->query('SELECT status, count(*) AS n FROM app.accounting_event_deliveries GROUP BY status') as $row) {
        $counts[$row['status']] = (int) $row['n'];
    }
    $oldest = $pdo->query("SELECT e.id, e.event_key, e.created_at FROM app.accounting_events e JOIN app.accounting_event_deliveries d ON d.event_id = e.id WHERE d.status = 'pending' ORDER BY e.id LIMIT 1")->fetch();
    return ['counts' => $counts, 'total' => array_sum($counts), 'last_event_id' => (int) $pdo->query('SELECT COALESCE(max(id), 0) FROM app.accounting_events')->fetchColumn(),
        'oldest_pending' => $oldest === false ? null : ['id' => (int) $oldest['id'], 'key' => $oldest['event_key'], 'created_at' => $oldest['created_at']]];
}

/**
 * Journals for the documents posted before the outbox, or missed: every posted receipt without one (suppliers and
 * customers are db/038's own doing). Safe to run again. Answers what it wrote.
 */
function accounting_backfill(PDO $pdo): array
{
    $written = ['goods_receipt' => 0, 'bill' => 0, 'invoice' => 0];
    $pdo->beginTransaction();
    foreach ($pdo->query("SELECT id FROM app.goods_receipts WHERE status = 'posted' ORDER BY received_at, id")->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $written['goods_receipt'] += accounting_receipt_event($pdo, (int) $id) !== null ? 1 : 0;
        $written['bill'] += accounting_receipt_bill_event($pdo, (int) $id) !== null ? 1 : 0;
    }
    // Shipments still standing only: one that was posted and reversed before the outbox was never owed.
    foreach ($pdo->query("SELECT id FROM app.removals WHERE status = 'posted' AND direction = 'out' ORDER BY removed_at, id")->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $written['invoice'] += accounting_removal_invoice_event($pdo, (int) $id) !== null ? 1 : 0;
    }
    $pdo->commit();
    return $written;
}

// ---- the connector's tokens ---------------------------------------------------------------------------------------

/** Make a token. Answers ['id', 'label', 'raw'] — the raw token exists only in this answer. */
function mint_accounting_token(PDO $pdo, string $label, ?int $createdBy, ?string $expiresOn = null): array
{
    $raw = 'cidacct_' . bin2hex(random_bytes(24));
    $statement = $pdo->prepare('INSERT INTO app.accounting_tokens (label, token_hash, token_hint, created_by, expires_at) VALUES (:label, :hash, :hint, :by, CAST(:expires AS date)) RETURNING id');
    $statement->execute(['label' => $label, 'hash' => hash('sha256', $raw), 'hint' => substr($raw, -4), 'by' => $createdBy, 'expires' => $expiresOn]);
    return ['id' => (int) $statement->fetchColumn(), 'label' => $label, 'raw' => $raw];
}

/** The live token a raw bearer value names (and its use recorded), or null. */
function accounting_token_use(PDO $pdo, string $raw): ?array
{
    if (!preg_match('/^cidacct_[a-f0-9]{48}$/', $raw)) {
        return null;
    }
    $statement = $pdo->prepare(<<<'SQL'
        UPDATE app.accounting_tokens SET last_used_at = now(), last_used_ip = :ip, use_count = use_count + 1
        WHERE token_hash = :hash AND revoked_at IS NULL AND (expires_at IS NULL OR expires_at > now())
        RETURNING id, label
    SQL);
    $statement->execute(['hash' => hash('sha256', $raw), 'ip' => client_ip()]);
    $row = $statement->fetch();
    return $row === false ? null : ['id' => (int) $row['id'], 'label' => $row['label']];
}
