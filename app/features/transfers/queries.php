<?php
declare(strict_types=1);

require_once __DIR__ . '/../inventory/queries.php';

const TRANSFER_STATUSES = ['draft' => 'Draft', 'posted' => 'Posted', 'cancelled' => 'Cancelled'];
const TRANSFER_SORTS = ['number' => 't.number', 'transferred_at' => 't.transferred_at', 'status' => 't.status'];
const TRANSFER_TAX_STATE_MESSAGE = 'Record a removal or return to move between bonded and tax-paid locations';

function find_transfers(PDO $pdo, string $search = '', ?string $status = null, string $sort = '-transferred_at', int $page = 1): array
{
    $where = [];
    $params = [];
    if ($search !== '') {
        $where[] = '(t.number ILIKE :s OR fl.name ILIKE :s OR tl.name ILIKE :s)';
        $params['s'] = '%' . $search . '%';
    }
    if ($status) { $where[] = 't.status = :status'; $params['status'] = $status; }
    $whereSql = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
    $from = ' FROM app.inventory_transfers t JOIN app.locations fl ON fl.id = t.from_location_id JOIN app.locations tl ON tl.id = t.to_location_id LEFT JOIN app.users u ON u.id = t.posted_by';
    return paged_query($pdo,
        'SELECT t.id, t.number, t.status, t.transferred_at, fl.name AS from_name, tl.name AS to_name, u.display_name AS posted_by_name,
                (SELECT count(*) FROM app.inventory_transfer_lines l WHERE l.transfer_id = t.id) AS line_count'
            . $from . $whereSql . ' ORDER BY ' . order_by($sort, TRANSFER_SORTS, '-transferred_at') . ', t.id DESC',
        'SELECT count(*)' . $from . $whereSql, $params, $page);
}

/** Header plus lines (with item, lot and cost facts) in $row['lines']. */
function find_transfer(PDO $pdo, int $id, bool $forUpdate = false): ?array
{
    $statement = $pdo->prepare(<<<'SQL'
        SELECT t.*, fl.name AS from_name, fl.tax_state AS from_tax_state, fl.premises_id AS from_premises_id,
               tl.name AS to_name, tl.tax_state AS to_tax_state, tl.premises_id AS to_premises_id,
               uc.display_name AS created_by_name, up.display_name AS posted_by_name, tv.name AS to_vessel_name
        FROM app.inventory_transfers t
        LEFT JOIN app.vessels tv ON tv.id = t.to_vessel_id
        JOIN app.locations fl ON fl.id = t.from_location_id
        JOIN app.locations tl ON tl.id = t.to_location_id
        LEFT JOIN app.users uc ON uc.id = t.created_by
        LEFT JOIN app.users up ON up.id = t.posted_by
        WHERE t.id = :id
    SQL . ($forUpdate ? ' FOR UPDATE OF t' : ''));
    $statement->execute(['id' => $id]);
    $row = $statement->fetch();
    if ($row === false) {
        return null;
    }
    $lines = $pdo->prepare(<<<'SQL'
        SELECT l.id, l.item_id, l.lot_id, l.qty_base, i.code AS item_code, i.name AS item_name, i.item_class, i.base_unit_code,
               lot.lot_number, lot.quality_status, lot.expires_on, lot.unit_cost_base
        FROM app.inventory_transfer_lines l
        JOIN app.items i ON i.id = l.item_id
        JOIN app.lots lot ON lot.id = l.lot_id
        WHERE l.transfer_id = :id ORDER BY l.id
    SQL);
    $lines->execute(['id' => $id]);
    $row['lines'] = $lines->fetchAll();
    return $row;
}

function replace_transfer_lines(PDO $pdo, int $transferId, array $lines): void
{
    $pdo->prepare('DELETE FROM app.inventory_transfer_lines WHERE transfer_id = :id')->execute(['id' => $transferId]);
    $insert = $pdo->prepare('INSERT INTO app.inventory_transfer_lines (transfer_id, item_id, lot_id, qty_base) VALUES (:t, :item, :lot, :qty)');
    foreach ($lines as $line) {
        $insert->execute(['t' => $transferId, 'item' => $line['item_id'], 'lot' => $line['lot_id'], 'qty' => $line['qty_base']]);
    }
}

/** Each line: item_id, lot_id, qty_base. Number from app.next_number('transfer'). */
function insert_transfer(PDO $pdo, int $fromLocationId, int $toLocationId, string $transferredAt, ?string $notes, int $createdBy, array $lines, ?int $toVesselId = null): array
{
    $statement = $pdo->prepare(<<<'SQL'
        INSERT INTO app.inventory_transfers (number, from_location_id, to_location_id, to_vessel_id, transferred_at, notes, created_by)
        VALUES (app.next_number('transfer'), :f, :t, :vessel, :at, :notes, :by)
        RETURNING id, number, status, from_location_id, to_location_id, to_vessel_id, transferred_at
    SQL);
    $statement->execute(['f' => $fromLocationId, 't' => $toLocationId, 'vessel' => $toVesselId, 'at' => $transferredAt, 'notes' => $notes, 'by' => $createdBy]);
    $row = $statement->fetch();
    replace_transfer_lines($pdo, (int) $row['id'], $lines);
    return $row;
}

function update_transfer(PDO $pdo, int $id, int $fromLocationId, int $toLocationId, string $transferredAt, ?string $notes, array $lines, ?int $toVesselId = null): array
{
    $statement = $pdo->prepare(<<<'SQL'
        UPDATE app.inventory_transfers SET from_location_id = :f, to_location_id = :t, to_vessel_id = :vessel, transferred_at = :at, notes = :notes
        WHERE id = :id AND status = 'draft'
        RETURNING id, number, status, from_location_id, to_location_id, to_vessel_id, transferred_at
    SQL);
    $statement->execute(['id' => $id, 'f' => $fromLocationId, 't' => $toLocationId, 'vessel' => $toVesselId, 'at' => $transferredAt, 'notes' => $notes]);
    $row = $statement->fetch();
    if ($row === false) {
        throw new RuntimeException('Only draft transfers can be edited.');
    }
    replace_transfer_lines($pdo, $id, $lines);
    return $row;
}

/**
 * Post a draft transfer: two ledger rows (transfer_out, transfer_in) per line sharing one group id. A transfer into
 * a tank (to_vessel_id) also puts its lot in that vessel (transfer_fill_vessel). Caller owns the transaction and the
 * activity log row. Returns the number, group ids, rows, and for a transfer into a tank 'vessel' (name) and 'warnings'.
 */
function post_transfer(PDO $pdo, int $id, int $actorId): array
{
    $transfer = find_transfer($pdo, $id, true) ?? throw new RuntimeException('That transfer does not exist.');
    if ($transfer['status'] !== 'draft') {
        throw new RuntimeException('Transfer ' . $transfer['number'] . ' is already ' . $transfer['status'] . '.');
    }
    if ($transfer['lines'] === []) {
        throw new RuntimeException('Transfer ' . $transfer['number'] . ' has no lines to post.');
    }
    if ($transfer['from_tax_state'] !== $transfer['to_tax_state']) {
        throw new RuntimeException(TRANSFER_TAX_STATE_MESSAGE . '.');
    }
    $from = (int) $transfer['from_location_id'];
    $to = (int) $transfer['to_location_id'];
    if ($transfer['to_vessel_id'] !== null && ($problem = transfer_into_tank_problem($pdo, (int) $transfer['to_vessel_id'], $to, $transfer['lines'])) !== null) {
        throw new RuntimeException($problem);
    }
    $groups = [];
    $rows = [];
    foreach ($transfer['lines'] as $line) {
        $qty = (float) $line['qty_base'];
        $balance = find_balance($pdo, (int) $line['item_id'], (int) $line['lot_id'], $from);
        if ($balance === null || round((float) $balance['qty_available'], 4) < round($qty, 4)) {
            throw new RuntimeException('Not enough of lot ' . $line['lot_number'] . ' at ' . $transfer['from_name'] . ': '
                . fmt_qty($balance['qty_available'] ?? 0, $line['base_unit_code'], 1, inventory_unit_kind($line['item_class'])) . ' available.');
        }
        $group = new_group_id();
        $groups[] = $group;
        $cost = (float) $line['unit_cost_base'];
        $key = 'transfer:' . $id . ':' . $line['id'] . ':';
        $out = insert_inventory_transaction($pdo, $group, 'transfer_out', (int) $line['item_id'], (int) $line['lot_id'], $from, (int) $transfer['from_premises_id'],
            -$qty, $cost, 'location', $to, null, 'none', 'transfer', $id, $key . 'out', (string) $transfer['transferred_at'], $actorId);
        $in = insert_inventory_transaction($pdo, $group, 'transfer_in', (int) $line['item_id'], (int) $line['lot_id'], $to, (int) $transfer['to_premises_id'],
            $qty, $cost, 'location', $from, null, 'none', 'transfer', $id, $key . 'in', (string) $transfer['transferred_at'], $actorId);
        $rows[] = ['lot' => $line['lot_number'], 'qty_base' => $qty, 'group_id' => $group, 'out' => $out['id'], 'in' => $in['id']];
    }
    $filled = $transfer['to_vessel_id'] === null ? []
        : transfer_fill_vessel($pdo, (int) $transfer['to_vessel_id'], (int) $transfer['lines'][0]['lot_id'], (float) $transfer['lines'][0]['qty_base'], (string) $transfer['transferred_at']);
    $statement = $pdo->prepare("UPDATE app.inventory_transfers SET status = 'posted', posted_by = :by, posted_at = now() WHERE id = :id AND status = 'draft'");
    $statement->execute(['id' => $id, 'by' => $actorId]);
    return ['number' => $transfer['number'], 'groups' => $groups, 'lines' => $rows] + $filled;
}

// A transfer into a tank ----------------------------------------------------------------------
// A vessel sits inside a location and holds one occupant. A transfer whose destination is the vessel's location may
// name the vessel: posting it opens an occupancy for the lot (or tops up the lot the vessel already holds), as a press
// run does for the juice it makes. Reversing the transfer takes the volume back out.

// The vessel helpers of app/features/batches/queries.php are not loaded here: that file and the inventory queries
// this feature builds on both declare find_reason_code_by_code, so the few statements needed are written out.

/** A vessel with its open occupant (occupancy_id, occupant_kind, occupant_id, occupancy_volume_l, occupant_label), or null. */
function transfer_find_vessel(PDO $pdo, int $id, bool $lock = false): ?array
{
    $statement = $pdo->prepare(<<<'SQL'
        SELECT v.id, v.name, v.kind, v.capacity_l, v.status, v.location_id, v.active,
               o.id AS occupancy_id, o.occupant_kind, o.occupant_id, o.volume_l AS occupancy_volume_l,
               CASE WHEN o.occupant_kind = 'batch' THEN ob.number WHEN o.occupant_kind = 'lot' THEN ol.lot_number END AS occupant_label
        FROM app.vessels v
        LEFT JOIN app.vessel_occupancies o ON o.vessel_id = v.id AND o.to_at IS NULL
        LEFT JOIN app.batches ob ON o.occupant_kind = 'batch' AND ob.id = o.occupant_id
        LEFT JOIN app.lots ol ON o.occupant_kind = 'lot' AND ol.id = o.occupant_id
        WHERE v.id = :id
    SQL . ($lock ? ' FOR UPDATE OF v' : ''));
    $statement->execute(['id' => $id]);
    $row = $statement->fetch();
    return $row === false ? null : $row;
}

/** The open occupancy of a lot (occupancy_id, vessel_id, volume_l, vessel_name), or null. */
function transfer_lot_occupancy(PDO $pdo, int $lotId): ?array
{
    $statement = $pdo->prepare(<<<'SQL'
        SELECT o.id AS occupancy_id, o.vessel_id, o.volume_l, v.name AS vessel_name
        FROM app.vessel_occupancies o JOIN app.vessels v ON v.id = o.vessel_id
        WHERE o.occupant_kind = 'lot' AND o.occupant_id = :id AND o.to_at IS NULL
    SQL);
    $statement->execute(['id' => $lotId]);
    $row = $statement->fetch();
    return $row === false ? null : $row;
}

/** Vessels a transfer to $locationId may fill: id => "name (capacity) — holds X". Presses are not offered. */
function transfer_vessel_options(PDO $pdo, ?int $locationId): array
{
    if ($locationId === null) {
        return [];
    }
    $statement = $pdo->prepare(<<<'SQL'
        SELECT v.id, v.name, v.capacity_l,
               CASE WHEN o.occupant_kind = 'batch' THEN ob.number WHEN o.occupant_kind = 'lot' THEN ol.lot_number END AS occupant_label
        FROM app.vessels v
        LEFT JOIN app.vessel_occupancies o ON o.vessel_id = v.id AND o.to_at IS NULL
        LEFT JOIN app.batches ob ON o.occupant_kind = 'batch' AND ob.id = o.occupant_id
        LEFT JOIN app.lots ol ON o.occupant_kind = 'lot' AND ol.id = o.occupant_id
        WHERE v.active AND v.kind <> 'press' AND v.location_id = :loc ORDER BY v.name
    SQL);
    $statement->execute(['loc' => $locationId]);
    $options = [];
    foreach ($statement->fetchAll() as $vessel) {
        $options[(int) $vessel['id']] = $vessel['name'] . ' (' . fmt_qty($vessel['capacity_l'], 'L') . ')' . ($vessel['occupant_label'] ? ' — holds ' . $vessel['occupant_label'] : '');
    }
    return $options;
}

/**
 * Why these lines cannot go into vessel $vesselId at $toLocationId, or null when they can. Each line carries item_id,
 * lot_id and qty_base. Locks the vessel row when $lock (posting).
 */
function transfer_into_tank_problem(PDO $pdo, int $vesselId, int $toLocationId, array $lines, bool $lock = true): ?string
{
    $vessel = transfer_find_vessel($pdo, $vesselId, $lock);
    if ($vessel === null || !$vessel['active'] || $vessel['kind'] === 'press') {
        return 'Choose a tank at the destination.';
    }
    if ((int) $vessel['location_id'] !== $toLocationId) {
        return 'Vessel ' . $vessel['name'] . ' is not at the destination location.';
    }
    $lines = array_values($lines);
    if (count($lines) !== 1) {
        return 'A transfer into a tank moves one lot: keep one line, or leave "Into tank" empty.';
    }
    $item = inventory_item_facts($pdo, [(int) $lines[0]['item_id']])[(int) $lines[0]['item_id']] ?? null;
    if ($item === null || $item['base_unit_code'] !== 'L') {
        return 'Only a liquid (an item measured by volume) can go into a tank.';
    }
    $lotId = (int) $lines[0]['lot_id'];
    if ($vessel['occupancy_id'] !== null && !($vessel['occupant_kind'] === 'lot' && (int) $vessel['occupant_id'] === $lotId)) {
        return 'Vessel ' . $vessel['name'] . ' holds ' . ($vessel['occupant_label'] ?? 'something') . '. Empty it first, or choose another tank.';
    }
    if ($vessel['occupancy_id'] === null && $vessel['status'] !== 'empty') {
        return 'Vessel ' . $vessel['name'] . ' is ' . humanize($vessel['status']) . '; set it to empty before filling it.';
    }
    $elsewhere = transfer_lot_occupancy($pdo, $lotId);
    if ($elsewhere !== null && (int) $elsewhere['vessel_id'] !== $vesselId) {
        return 'That lot is already in vessel ' . $elsewhere['vessel_name'] . '; a lot sits in one vessel at a time.';
    }
    return null;
}

/** Puts $liters of a lot into a vessel checked by transfer_into_tank_problem. Returns ['vessel' => name, 'warnings' => [...]]. */
function transfer_fill_vessel(PDO $pdo, int $vesselId, int $lotId, float $liters, string $at): array
{
    $vessel = transfer_find_vessel($pdo, $vesselId, true) ?? throw new RuntimeException('The tank no longer exists.');
    $total = round($liters + (float) ($vessel['occupancy_volume_l'] ?? 0), 3);
    if ($vessel['occupancy_id'] !== null) {
        $pdo->prepare('UPDATE app.vessel_occupancies SET volume_l = :vol WHERE id = :id')->execute(['vol' => $total, 'id' => $vessel['occupancy_id']]);
    } else {
        $pdo->prepare("INSERT INTO app.vessel_occupancies (vessel_id, occupant_kind, occupant_id, volume_l, from_at) VALUES (:v, 'lot', :lot, :vol, :at)")
            ->execute(['v' => $vesselId, 'lot' => $lotId, 'vol' => $total, 'at' => $at]);
        $pdo->prepare("UPDATE app.vessels SET status = 'in_use' WHERE id = :id")->execute(['id' => $vesselId]);
    }
    $warnings = $total <= (float) $vessel['capacity_l'] + 0.0005 ? []
        : ['Vessel ' . $vessel['name'] . ' holds ' . fmt_qty($vessel['capacity_l'], 'L') . '; ' . fmt_qty($total, 'L') . ' is above its capacity.'];
    return ['vessel' => $vessel['name'], 'warnings' => $warnings];
}

/** Reversing a posted transfer into a tank: takes each line's volume back out of the vessel, if its lot is still in it. */
function transfer_empty_vessel(PDO $pdo, array $transfer, string $at): void
{
    if ($transfer['to_vessel_id'] === null) {
        return;
    }
    foreach ($transfer['lines'] as $line) {
        $occupancy = transfer_lot_occupancy($pdo, (int) $line['lot_id']);
        if ($occupancy === null || (int) $occupancy['vessel_id'] !== (int) $transfer['to_vessel_id']) {
            continue;
        }
        $remaining = round((float) $occupancy['volume_l'] - (float) $line['qty_base'], 3);
        if ($remaining <= 0.0005) {
            $pdo->prepare('UPDATE app.vessel_occupancies SET to_at = GREATEST(:at::timestamptz, from_at) WHERE id = :id AND to_at IS NULL')->execute(['at' => $at, 'id' => $occupancy['occupancy_id']]);
            $pdo->prepare("UPDATE app.vessels SET status = 'empty' WHERE id = :id")->execute(['id' => $occupancy['vessel_id']]);
        } else {
            $pdo->prepare('UPDATE app.vessel_occupancies SET volume_l = :vol WHERE id = :id')->execute(['vol' => $remaining, 'id' => $occupancy['occupancy_id']]);
        }
    }
}

function cancel_transfer(PDO $pdo, int $id, int $actorId): bool
{
    $statement = $pdo->prepare("UPDATE app.inventory_transfers SET status = 'cancelled' WHERE id = :id AND status = 'draft'");
    $statement->execute(['id' => $id]);
    return $statement->rowCount() === 1;
}

/** Released lots with available stock at a location for one item, FEFO order. */
function find_lots_at_location(PDO $pdo, int $itemId, int $locationId): array
{
    $statement = $pdo->prepare(<<<'SQL'
        SELECT lot_id, lot_number, expires_on, received_on, qty_on_hand, qty_available, base_unit_code, item_class
        FROM app.v_lot_balances
        WHERE item_id = :item AND location_id = :loc AND quality_status = 'released' AND qty_available > 0
        ORDER BY expires_on NULLS LAST, received_on, lot_id
    SQL);
    $statement->execute(['item' => $itemId, 'loc' => $locationId]);
    return $statement->fetchAll();
}

/** Attach the lot choices and item facts each form line needs to render. */
function transfer_prepare_lines(PDO $pdo, ?int $fromLocationId, array $lines): array
{
    $facts = inventory_item_facts($pdo, array_map(static fn($l) => (int) ($l['item_id'] ?? 0), $lines));
    foreach ($lines as $n => $line) {
        $itemId = (int) ($line['item_id'] ?? 0);
        $lines[$n]['item_facts'] = $facts[$itemId] ?? null;
        $lines[$n]['lots'] = $itemId && $fromLocationId ? find_lots_at_location($pdo, $itemId, $fromLocationId) : [];
    }
    return $lines;
}
