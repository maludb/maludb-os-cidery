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
        SELECT l.line_no, l.qty_base, l.unit_cost_base, round(l.qty_base * l.unit_cost_base, 2) AS amount,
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
                . ($line['lot_number'] !== null ? ', lot ' . $line['lot_number'] : ''),
            'item' => ['id' => (int) $line['item_id'], 'code' => $line['item_code'], 'name' => $line['item_name'], 'class' => $line['item_class']],
            'lot' => $line['lot_id'] === null ? null : ['id' => (int) $line['lot_id'], 'number' => $line['lot_number']],
            'quantity' => (string) $line['qty_base'], 'unit' => $line['base_unit_code'], 'unit_cost' => (string) $line['unit_cost_base'],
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
    $written = ['goods_receipt' => 0];
    $pdo->beginTransaction();
    foreach ($pdo->query("SELECT id FROM app.goods_receipts WHERE status = 'posted' ORDER BY received_at, id")->fetchAll(PDO::FETCH_COLUMN) as $id) {
        if (accounting_receipt_event($pdo, (int) $id) !== null) {
            $written['goods_receipt']++;
        }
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
