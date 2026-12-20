<?php
declare(strict_types=1);

require_once __DIR__ . '/ledger.php';

const INVENTORY_PAGE_SIZE = 50;
/** The two On hand screens: finished product is item_class finished_good; materials is everything else. */
const INVENTORY_KINDS = [
    'materials' => ['screen' => 'inventory-materials', 'title' => 'Materials', 'crumb' => 'Materials', 'empty' => 'No materials match.'],
    'finished' => ['screen' => 'inventory-finished', 'title' => 'Finished product', 'crumb' => 'Finished product', 'empty' => 'No finished product matches.'],
];
const INVENTORY_BALANCE_SORTS = ['item_name' => 'item_name', 'lot_number' => 'lot_number', 'location_name' => 'location_name', 'qty_on_hand' => 'qty_on_hand', 'expires_on' => 'expires_on'];
const INVENTORY_MOVEMENT_SORTS = ['occurred_at' => 't.occurred_at', 'item_name' => 'i.name', 'qty_base' => 't.qty_base'];
const INVENTORY_REORDER_SORTS = ['name' => 'name', 'qty_available' => 'qty_available', 'shortfall' => '(reorder_point_base - qty_available - qty_on_order)'];
const INVENTORY_TXN_TYPES = [
    'receipt' => 'Receipt', 'issue' => 'Issue', 'transfer_out' => 'Transfer out', 'transfer_in' => 'Transfer in', 'adjustment' => 'Adjustment',
    'count_correction' => 'Count correction', 'production_output' => 'Production output', 'packaging_output' => 'Packaging output',
    'removal' => 'Removal', 'return' => 'Return', 'destruction' => 'Destruction', 'reversal' => 'Reversal',
];
const INVENTORY_TXN_COLORS = [
    'receipt' => 'success', 'transfer_in' => 'success', 'production_output' => 'success', 'packaging_output' => 'success', 'return' => 'success',
    'issue' => 'info', 'transfer_out' => 'info', 'removal' => 'info',
    'adjustment' => 'warning', 'count_correction' => 'warning',
    'destruction' => 'danger', 'reversal' => 'danger',
];
const INVENTORY_REFERENCE_URLS = ['goods_receipt' => '/receipts/', 'transfer' => '/transfers/', 'adjustment' => '/adjustments/', 'count' => '/counts/',
    'press_run' => '/press-runs/', 'packaging_run' => '/packaging-runs/', 'removal' => '/removals/', 'return' => '/removals/'];

/** Display-unit kind for an item class (fruit weights use the fruit unit). */
function inventory_unit_kind(?string $itemClass): string
{
    return $itemClass === 'fruit' ? 'fruit' : 'default';
}

/** On hand by item, lot and location (app.v_lot_balances). Filters: item_class, item_classes (allowed set), location_id, item_id. */
function find_inventory_balances(PDO $pdo, string $search = '', array $filters = [], string $sort = 'item_name', int $page = 1): array
{
    $where = [];
    $params = [];
    if ($search !== '') {
        $where[] = '(item_name ILIKE :s OR item_code ILIKE :s OR lot_number ILIKE :s)';
        $params['s'] = '%' . $search . '%';
    }
    if (!empty($filters['item_class'])) { $where[] = 'item_class = :ic'; $params['ic'] = $filters['item_class']; }
    if (!empty($filters['item_classes'])) { $where[] = 'item_class = ANY(:ics::text[])'; $params['ics'] = '{' . implode(',', $filters['item_classes']) . '}'; }
    if (!empty($filters['location_id'])) { $where[] = 'location_id = :loc'; $params['loc'] = (int) $filters['location_id']; }
    if (!empty($filters['item_id'])) { $where[] = 'item_id = :item'; $params['item'] = (int) $filters['item_id']; }
    $whereSql = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
    return paged_query($pdo,
        'SELECT * FROM app.v_lot_balances' . $whereSql . ' ORDER BY ' . order_by($sort, INVENTORY_BALANCE_SORTS, 'item_name') . ', item_name, lot_number, location_name',
        'SELECT count(*) FROM app.v_lot_balances' . $whereSql, $params, $page, INVENTORY_PAGE_SIZE);
}

/**
 * The shipping inside a lot's unit cost, per base unit (db/041): the share of its purchase order's shipping that its
 * receipt line took, over the quantity received. SQL over the lot id expression given; NULL for a lot not received.
 * A lot's unit cost without shipping is its unit_cost_base less this.
 */
function inventory_lot_shipping_sql(string $lotId): string
{
    return '(SELECT CASE WHEN grl.qty_base > 0 THEN grl.shipping_cost / grl.qty_base ELSE 0 END FROM app.goods_receipt_lines grl WHERE grl.lot_id = ' . $lotId . ' ORDER BY grl.id LIMIT 1)';
}

const INVENTORY_ITEM_SORTS = ['item_name' => 'item_name', 'lots' => 'lot_count', 'qty_on_hand' => 'qty_on_hand', 'expires_on' => 'expires_on'];

/** The row filters of the On hand screens over app.v_lot_balances $alias: item_class, item_classes (allowed set), location_id. */
function inventory_on_hand_where(array $filters, array &$params, string $alias = ''): array
{
    $c = $alias === '' ? '' : $alias . '.';
    $where = [];
    if (!empty($filters['item_class'])) { $where[] = $c . 'item_class = :ic'; $params['ic'] = $filters['item_class']; }
    if (!empty($filters['item_classes'])) { $where[] = $c . 'item_class = ANY(:ics::text[])'; $params['ics'] = '{' . implode(',', $filters['item_classes']) . '}'; }
    if (!empty($filters['location_id'])) { $where[] = $c . 'location_id = :loc'; $params['loc'] = (int) $filters['location_id']; }
    return $where;
}

/**
 * On hand by item — one row an item, its lots and locations summed (the On hand screens): lot_count, qty_on_hand,
 * qty_allocated, qty_available, value_at_lot_cost, the earliest expires_on, and the average cost of what is on hand per
 * base unit with shipping (avg_cost_base) and the shipping in it (avg_shipping_base); both null with nothing on hand. Search matches the item's name or code, or the
 * number of one of its lots (the totals stay the item's whole stock under the filters).
 */
function find_inventory_items_on_hand(PDO $pdo, string $search = '', array $filters = [], string $sort = 'item_name', int $page = 1): array
{
    $params = [];
    $where = inventory_on_hand_where($filters, $params);
    if ($search !== '') {
        $where[] = '(item_name ILIKE :s OR item_code ILIKE :s OR item_id IN (SELECT item_id FROM app.v_lot_balances WHERE lot_number ILIKE :s))';
        $params['s'] = '%' . $search . '%';
    }
    $whereSql = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
    return paged_query($pdo,
        'SELECT item_id, item_code, item_name, item_class, base_unit_code, count(DISTINCT lot_id) AS lot_count, sum(qty_on_hand) AS qty_on_hand,
                sum(qty_allocated) AS qty_allocated, sum(qty_available) AS qty_available, sum(value_at_lot_cost) AS value_at_lot_cost, min(expires_on) AS expires_on,
                sum(value_at_lot_cost) / NULLIF(sum(qty_on_hand), 0) AS avg_cost_base,
                sum(qty_on_hand * COALESCE(' . inventory_lot_shipping_sql('v_lot_balances.lot_id') . ', 0)) / NULLIF(sum(qty_on_hand), 0) AS avg_shipping_base,
                (SELECT it.stock_unit_code FROM app.items it WHERE it.id = v_lot_balances.item_id) AS stock_unit_code
           FROM app.v_lot_balances' . $whereSql . ' GROUP BY item_id, item_code, item_name, item_class, base_unit_code
          ORDER BY ' . order_by($sort, INVENTORY_ITEM_SORTS, 'item_name') . ', item_name, item_code',
        'SELECT count(DISTINCT item_id) FROM app.v_lot_balances' . $whereSql, $params, $page, INVENTORY_PAGE_SIZE);
}

/**
 * What makes up the on-hand quantity of some items: item_id => the v_lot_balances rows (a lot at a location), oldest first,
 * each with where the lot came from — supplier_name, the receipt (receipt_id, receipt_number) and its purchase order
 * (purchase_order_id, purchase_order_number), all null for a lot that was not received (pressed, produced, packaged) —
 * and shipping_per_base, the shipping inside its unit_cost_base (0 when none).
 */
function find_inventory_lots_by_item(PDO $pdo, array $itemIds, array $filters = []): array
{
    if ($itemIds === []) {
        return [];
    }
    $params = ['ids' => '{' . implode(',', array_map('intval', $itemIds)) . '}'];
    $where = array_merge(['b.item_id = ANY(:ids::bigint[])'], inventory_on_hand_where($filters, $params, 'b'));
    $statement = $pdo->prepare('SELECT b.*, COALESCE(' . inventory_lot_shipping_sql('b.lot_id') . ', 0) AS shipping_per_base, s.name AS supplier_name, r.id AS receipt_id, r.number AS receipt_number, po.id AS purchase_order_id, po.number AS purchase_order_number
          FROM app.v_lot_balances b
          JOIN app.lots l ON l.id = b.lot_id
          LEFT JOIN app.suppliers s ON s.id = l.supplier_id
          LEFT JOIN LATERAL (SELECT grl.goods_receipt_id FROM app.goods_receipt_lines grl WHERE grl.lot_id = b.lot_id ORDER BY grl.id LIMIT 1) g ON true
          LEFT JOIN app.goods_receipts r ON r.id = g.goods_receipt_id
          LEFT JOIN app.purchase_orders po ON po.id = r.purchase_order_id
         WHERE ' . implode(' AND ', $where) . ' ORDER BY COALESCE(b.received_on, b.produced_on), b.lot_number, b.location_name');
    $statement->execute($params);
    $byItem = [];
    foreach ($statement->fetchAll() as $row) {
        $byItem[(int) $row['item_id']][] = $row;
    }
    return $byItem;
}

const INVENTORY_MOVEMENT_FROM = <<<'SQL'
     FROM app.inventory_transactions t
     JOIN app.items i ON i.id = t.item_id
     JOIN app.lots l ON l.id = t.lot_id
     JOIN app.locations loc ON loc.id = t.location_id
     LEFT JOIN app.reason_codes rc ON rc.id = t.reason_code_id
     LEFT JOIN app.users u ON u.id = t.actor_id
SQL;

function inventory_movement_where(array $filters, array &$params): string
{
    $where = [];
    foreach (['item_id' => 't.item_id', 'lot_id' => 't.lot_id', 'location_id' => 't.location_id'] as $key => $column) {
        if (!empty($filters[$key])) { $where[] = $column . ' = :' . $key; $params[$key] = (int) $filters[$key]; }
    }
    if (!empty($filters['txn_type'])) { $where[] = 't.txn_type = :txn_type'; $params['txn_type'] = $filters['txn_type']; }
    if (!empty($filters['date_from'])) { $where[] = 't.occurred_at >= :date_from::date'; $params['date_from'] = $filters['date_from']; }
    if (!empty($filters['date_to'])) { $where[] = "t.occurred_at < (:date_to::date + 1)"; $params['date_to'] = $filters['date_to']; }
    return $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
}

/** Ledger history. Filters: item_id, lot_id, location_id, txn_type, date_from, date_to (Y-m-d). */
function find_inventory_movements(PDO $pdo, array $filters = [], string $sort = '-occurred_at', int $page = 1): array
{
    $params = [];
    $whereSql = inventory_movement_where($filters, $params);
    return paged_query($pdo,
        'SELECT t.id, t.group_id, t.txn_type, t.occurred_at, t.qty_base, t.reference_kind, t.reference_id, t.note, t.item_id, i.name AS item_name, i.base_unit_code, i.item_class,
                t.lot_id, l.lot_number, t.location_id, loc.name AS location_name, rc.code AS reason_code, u.display_name AS actor_name'
            . INVENTORY_MOVEMENT_FROM . $whereSql . ' ORDER BY ' . order_by($sort, INVENTORY_MOVEMENT_SORTS, '-occurred_at') . ', t.id DESC',
        'SELECT count(*)' . INVENTORY_MOVEMENT_FROM . $whereSql, $params, $page, INVENTORY_PAGE_SIZE);
}

/** Newest-first ledger rows of one lot, for the lot detail Movements tab. */
function find_lot_movements(PDO $pdo, int $lotId, int $limit = 200): array
{
    $statement = $pdo->prepare('SELECT t.id, t.group_id, t.txn_type, t.occurred_at, t.qty_base, t.reference_kind, t.reference_id, i.base_unit_code, i.item_class,
            loc.name AS location_name, rc.code AS reason_code, u.display_name AS actor_name'
        . INVENTORY_MOVEMENT_FROM . ' WHERE t.lot_id = :lot ORDER BY t.occurred_at DESC, t.id DESC LIMIT ' . (int) $limit);
    $statement->execute(['lot' => $lotId]);
    return $statement->fetchAll();
}

/** Items below their reorder point (app.v_item_stock). */
function find_reorder_items(PDO $pdo, ?string $itemClass = null, string $sort = 'name', int $page = 1): array
{
    $where = ['below_reorder_point'];
    $params = [];
    if ($itemClass) { $where[] = 'item_class = :ic'; $params['ic'] = $itemClass; }
    $whereSql = ' WHERE ' . implode(' AND ', $where);
    return paged_query($pdo,
        'SELECT *, (reorder_point_base - qty_available - qty_on_order) AS shortfall FROM app.v_item_stock' . $whereSql . ' ORDER BY ' . order_by($sort, INVENTORY_REORDER_SORTS, 'name'),
        'SELECT count(*) FROM app.v_item_stock' . $whereSql, $params, $page, INVENTORY_PAGE_SIZE);
}

function find_item_stock(PDO $pdo, int $itemId): ?array
{
    $statement = $pdo->prepare('SELECT * FROM app.v_item_stock WHERE item_id = :id');
    $statement->execute(['id' => $itemId]);
    $row = $statement->fetch();
    return $row === false ? null : $row;
}

/** One balance row (item, lot, location) with availability; null when none exists. */
function find_balance(PDO $pdo, int $itemId, int $lotId, int $locationId): ?array
{
    $statement = $pdo->prepare('SELECT * FROM app.v_lot_balances WHERE item_id = :i AND lot_id = :l AND location_id = :loc');
    $statement->execute(['i' => $itemId, 'l' => $lotId, 'loc' => $locationId]);
    $row = $statement->fetch();
    return $row === false ? null : $row;
}

/** Balances of one item by lot and location, for the item detail Stock tab. */
function find_item_balances(PDO $pdo, int $itemId): array
{
    $statement = $pdo->prepare('SELECT * FROM app.v_lot_balances WHERE item_id = :id ORDER BY lot_number, location_name');
    $statement->execute(['id' => $itemId]);
    return $statement->fetchAll();
}

/** Active locations keyed by id: [id, name, tax_state, premises_id, allow_negative, area_name]; racks follow their area in rack-number order. */
function inventory_locations(PDO $pdo): array
{
    $rows = $pdo->query(<<<'SQL'
        SELECT l.id, l.name, l.tax_state, l.premises_id, l.allow_negative, a.name AS area_name
        FROM app.locations l LEFT JOIN app.locations a ON a.id = l.parent_location_id
        WHERE l.active ORDER BY COALESCE(a.name, l.name), l.parent_location_id IS NOT NULL, app.rack_sort_key(l.rack_number)
    SQL)->fetchAll();
    $byId = [];
    foreach ($rows as $row) {
        $byId[(int) $row['id']] = $row;
    }
    return $byId;
}

/** id => "Name (Bonded)", or "Area · Rack 7 (Bonded)" for a rack, optionally limited to one tax state. */
function inventory_location_options(array $locations, ?string $taxState = null, ?int $excludeId = null): array
{
    $options = [];
    foreach ($locations as $id => $location) {
        if ($taxState !== null && $location['tax_state'] !== $taxState) { continue; }
        if ($excludeId !== null && $id === $excludeId) { continue; }
        $name = ($location['area_name'] ?? null) !== null ? $location['area_name'] . ' · ' . $location['name'] : $location['name'];
        $options[$id] = $name . ' (' . humanize($location['tax_state']) . ')';
    }
    return $options;
}

/** Active reason codes for one applies_to value, id => "CODE – Name". */
function inventory_reason_options(PDO $pdo, string $appliesTo): array
{
    $statement = $pdo->prepare('SELECT id, code || \' – \' || name AS label FROM app.reason_codes WHERE active AND applies_to = :a ORDER BY code');
    $statement->execute(['a' => $appliesTo]);
    return array_column($statement->fetchAll(), 'label', 'id');
}

function find_reason_code_by_code(PDO $pdo, string $code): ?array
{
    $statement = $pdo->prepare('SELECT * FROM app.reason_codes WHERE code = :c');
    $statement->execute(['c' => $code]);
    $row = $statement->fetch();
    return $row === false ? null : $row;
}

/** Item facts the document forms need (base unit, class, display kind), keyed by item id. */
function inventory_item_facts(PDO $pdo, array $itemIds): array
{
    $itemIds = array_values(array_unique(array_map('intval', $itemIds)));
    if ($itemIds === []) {
        return [];
    }
    $statement = $pdo->query('SELECT id, code, name, item_class, base_unit_code FROM app.items WHERE id IN (' . implode(',', $itemIds) . ')');
    $facts = [];
    foreach ($statement->fetchAll() as $row) {
        $row['kind'] = inventory_unit_kind($row['item_class']);
        $facts[(int) $row['id']] = $row;
    }
    return $facts;
}

/** Resolve exact-match prefill names to ids: ['item' => code, 'lot_number' => number, 'location' => name]. */
function inventory_resolve_prefill(PDO $pdo, string $itemCode, string $lotNumber, string $locationName): array
{
    $find = static function (string $sql, string $value) use ($pdo): ?int {
        if ($value === '') { return null; }
        $statement = $pdo->prepare($sql);
        $statement->execute(['v' => $value]);
        $id = $statement->fetchColumn();
        return $id === false ? null : (int) $id;
    };
    return [
        'item_id' => $find('SELECT id FROM app.items WHERE lower(code) = lower(:v)', $itemCode),
        'lot_id' => $find('SELECT id FROM app.lots WHERE lower(lot_number) = lower(:v)', $lotNumber),
        'location_id' => $find('SELECT id FROM app.locations WHERE lower(name) = lower(:v)', $locationName),
    ];
}

/** Items that have available stock at a location, id => "CODE — Name". */
function inventory_items_at_location(PDO $pdo, int $locationId, bool $releasedOnly = true): array
{
    $statement = $pdo->prepare('SELECT DISTINCT item_id, item_code, item_name FROM app.v_lot_balances WHERE location_id = :loc AND qty_available > 0'
        . ($releasedOnly ? " AND quality_status = 'released'" : '') . ' ORDER BY item_code');
    $statement->execute(['loc' => $locationId]);
    $options = [];
    foreach ($statement->fetchAll() as $row) {
        $options[(int) $row['item_id']] = $row['item_code'] . ' — ' . $row['item_name'];
    }
    return $options;
}
