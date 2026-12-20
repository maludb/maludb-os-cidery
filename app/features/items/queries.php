<?php
declare(strict_types=1);

// Item classes live in app.item_classes (017): see item_class_options(). Built-in codes keep
// behaviour in PHP (fruit, juice, finished_good...); every class also behaves by its flags (028).
// A class's kind (025): product lists its items under Inventory, Finished product; every other kind under Inventory, Materials.
const ITEM_CLASS_KINDS = ['ingredient' => 'Ingredient', 'packaging' => 'Packaging', 'in_process' => 'In-Process', 'product' => 'Product', 'other' => 'Other'];
const ITEM_CLASS_CODE_PATTERN = '/^[a-z][a-z0-9_]{1,29}$/';
const ITEM_QUARANTINE_CLASSES = ['fruit', 'juice', 'yeast', 'additive'];
const ITEM_RECEIPT_STATUSES = ['quarantine' => 'Quarantine', 'released' => 'Released'];
const ITEM_CONSUMPTION_MODES = ['explicit' => 'Explicit', 'backflush' => 'Backflush'];
const ITEM_COSTING_METHODS = ['actual_lot' => 'Actual (lot cost)', 'standard' => 'Standard'];
const ITEM_TTB_CATEGORIES = ['none' => 'None', 'fruit' => 'Fruit', 'juice' => 'Juice', 'concentrate' => 'Concentrate', 'sugar' => 'Sugar', 'other' => 'Other'];
const ITEM_SORTS = ['code' => 'i.code', 'name' => 'i.name', 'item_class' => 'i.item_class'];

const ITEM_COLUMNS = 'i.id, i.code, i.name, i.item_class, i.base_unit_code, i.recipe_unit_code, i.lot_controlled, i.catch_weight, i.shelf_life_days, i.default_receipt_status,
    i.consumption_mode, i.costing_method, i.standard_cost_per_base, i.reorder_point_base, i.min_qty_base, i.max_qty_base,
    i.ttb_material_category, i.units_per_case, i.stock_unit_code, i.recipe_target_price, i.purchase_description, i.manufacturer, i.manufacturer_part_no, i.active, i.notes, i.created_at, i.updated_at';

/** Every item class row by code, in display order; cached for the request. */
function item_class_rows(PDO $pdo): array
{
    if (!isset($GLOBALS['__item_class_rows'])) {
        $rows = [];
        foreach ($pdo->query('SELECT id, code, name, kind, purchasable, recipe_ingredient, packaging_component, co_product, display_order, is_builtin, active, notes FROM app.item_classes ORDER BY display_order, name') as $row) {
            $rows[$row['code']] = $row;
        }
        $GLOBALS['__item_class_rows'] = $rows;
    }
    return $GLOBALS['__item_class_rows'];
}

/** Forget the cached rows after a class is saved. */
function item_class_cache_reset(): void
{
    unset($GLOBALS['__item_class_rows']);
}

/** The On hand screen that lists a kind's items: 'finished' for product, 'material' for every other kind. */
function item_class_screen(string $kind): string
{
    return $kind === 'product' ? 'finished' : 'material';
}

/**
 * Item classes as code => name for selects and filters. $screen limits to the classes of one On hand
 * screen, 'material' or 'finished' (item_class_screen()); inactive classes are left out unless $activeOnly is false or the code is in $keepCodes (an
 * existing record's class stays selectable).
 */
function item_class_options(PDO $pdo, ?string $screen = null, bool $activeOnly = true, array $keepCodes = []): array
{
    $options = [];
    foreach (item_class_rows($pdo) as $code => $row) {
        if ($screen !== null && item_class_screen($row['kind']) !== $screen) { continue; }
        if ($activeOnly && !$row['active'] && !in_array($code, $keepCodes, true)) { continue; }
        $options[$code] = $row['name'];
    }
    return $options;
}

/** The display name of a class, or the code when it is unknown. */
function item_class_name(PDO $pdo, ?string $code): string
{
    return item_class_rows($pdo)[$code]['name'] ?? (string) $code;
}

/** Active class codes with a behaviour flag set: 'purchasable', 'recipe_ingredient', 'packaging_component' or 'co_product'. */
function item_classes_where(PDO $pdo, string $flag): array
{
    $codes = [];
    foreach (item_class_rows($pdo) as $code => $row) {
        if ($row['active'] && !empty($row[$flag])) { $codes[] = $code; }
    }
    return $codes;
}

/** Default receipt status for a class: quarantine for fruit, juice, yeast, additive; released otherwise. */
function items_default_receipt_status(string $itemClass): string
{
    return in_array($itemClass, ITEM_QUARANTINE_CLASSES, true) ? 'quarantine' : 'released';
}

/** Base-unit options (app.units where is_base) as code => "code (name)". */
function items_base_unit_options(): array
{
    $options = [];
    foreach (unit_table() as $code => $unit) {
        if ($unit['is_base']) {
            $options[$code] = $code . ' (' . $unit['name'] . ')';
        }
    }
    return $options;
}

/** Fruit weights use the fruit display unit. */
function items_unit_kind(?string $itemClass): string
{
    return $itemClass === 'fruit' ? 'fruit' : 'default';
}

/** A number without trailing zeros, for form inputs and factor text. */
function items_plain_number(float|string|null $value, int $decimals = 8): string
{
    if ($value === null || $value === '') {
        return '';
    }
    $text = number_format((float) $value, $decimals, '.', '');
    return str_contains($text, '.') ? rtrim(rtrim($text, '0'), '.') : $text;
}

/** An items row converted to the values the form shows (quantities and cost in display units). */
function items_form_values(array $item): array
{
    $base = (string) $item['base_unit_code'];
    $kind = items_unit_kind($item['item_class']);
    $item['reorder_point'] = items_plain_number(to_display($item['reorder_point_base'], $base, $kind), 3);
    $item['min_qty'] = items_plain_number(to_display($item['min_qty_base'], $base, $kind), 3);
    $item['max_qty'] = items_plain_number(to_display($item['max_qty_base'], $base, $kind), 3);
    $item['standard_cost_per_base'] = $item['standard_cost_per_base'] === null ? ''
        : items_plain_number((float) $item['standard_cost_per_base'] * unit_factor(display_unit($base, $kind)), 3);
    return $item;
}

function find_items(PDO $pdo, string $search = '', string $sort = 'code', int $page = 1, ?string $itemClass = null, bool $activeOnly = true): array
{
    $clauses = [];
    $params = [];
    if ($search !== '') {
        $clauses[] = '(i.code ILIKE :s OR i.name ILIKE :s)';
        $params['s'] = '%' . $search . '%';
    }
    if ($itemClass !== null && $itemClass !== '') {
        $clauses[] = 'i.item_class = :item_class';
        $params['item_class'] = $itemClass;
    }
    if ($activeOnly) {
        $clauses[] = 'i.active';
    }
    $where = $clauses === [] ? '' : ' WHERE ' . implode(' AND ', $clauses);
    return paged_query(
        $pdo,
        'SELECT ' . ITEM_COLUMNS . ' FROM app.items i' . $where . ' ORDER BY ' . order_by($sort, ITEM_SORTS, 'code'),
        'SELECT count(*) FROM app.items i' . $where,
        $params,
        $page
    );
}

function find_item(PDO $pdo, int $id): ?array
{
    $statement = $pdo->prepare('SELECT ' . ITEM_COLUMNS . ' FROM app.items i WHERE i.id = :id');
    $statement->execute(['id' => $id]);
    $row = $statement->fetch();
    return $row === false ? null : $row;
}

function find_item_by_code(PDO $pdo, string $code): ?array
{
    $statement = $pdo->prepare('SELECT ' . ITEM_COLUMNS . ' FROM app.items i WHERE lower(i.code) = lower(:code)');
    $statement->execute(['code' => $code]);
    $row = $statement->fetch();
    return $row === false ? null : $row;
}

/** Active items as id => "CODE — Name", optionally limited to a list of item classes. */
function item_options(PDO $pdo, ?array $classes = null): array
{
    $sql = 'SELECT id, code || \' — \' || name AS label FROM app.items WHERE active';
    $params = [];
    if ($classes !== null) {
        if ($classes === []) {
            return [];
        }
        $marks = [];
        foreach (array_values($classes) as $i => $class) {
            $marks[] = ':c' . $i;
            $params['c' . $i] = $class;
        }
        $sql .= ' AND item_class IN (' . implode(', ', $marks) . ')';
    }
    $statement = $pdo->prepare($sql . ' ORDER BY code');
    $statement->execute($params);
    return array_column($statement->fetchAll(), 'label', 'id');
}

/** Sets the unit new recipe lines for the item start in; null clears it (the display unit applies). Kept apart from insert_item/update_item, which other callers share. */
function set_item_recipe_unit(PDO $pdo, int $id, ?string $unitCode): array
{
    $pdo->prepare('UPDATE app.items SET recipe_unit_code = :unit WHERE id = :id')->execute(['unit' => $unitCode, 'id' => $id]);
    return find_item($pdo, $id);
}

/** Sets the unit the item's stock is shown in on the On hand screens; null clears it (the display unit applies). */
function set_item_stock_unit(PDO $pdo, int $id, ?string $unitCode): array
{
    $pdo->prepare('UPDATE app.items SET stock_unit_code = :unit WHERE id = :id')->execute(['unit' => $unitCode, 'id' => $id]);
    return find_item($pdo, $id);
}

/** Sets the item's estimated cost per recipe unit, used to estimate what a recipe costs to make; null clears it. */
function set_item_recipe_target_price(PDO $pdo, int $id, ?float $price): array
{
    $pdo->prepare('UPDATE app.items SET recipe_target_price = :price WHERE id = :id')->execute(['price' => $price, 'id' => $id]);
    return find_item($pdo, $id);
}

/** The item's description for suppliers, who makes it and their own number for it (db/040); each may be null. */
function set_item_purchase_identity(PDO $pdo, int $id, ?string $description, ?string $manufacturer, ?string $partNo): array
{
    $pdo->prepare('UPDATE app.items SET purchase_description = :d, manufacturer = :m, manufacturer_part_no = :p WHERE id = :id')->execute(['d' => $description, 'm' => $manufacturer, 'p' => $partNo, 'id' => $id]);
    return find_item($pdo, $id);
}

/** An item's named purchasing details in their order: rows of name, value (app.item_details, db/040). */
function find_item_details(PDO $pdo, int $itemId): array
{
    $statement = $pdo->prepare('SELECT name, value FROM app.item_details WHERE item_id = :id ORDER BY position, id');
    $statement->execute(['id' => $itemId]);
    return $statement->fetchAll();
}

/** Replace an item's details with the given rows of name, value, in the order given. */
function replace_item_details(PDO $pdo, int $itemId, array $details): void
{
    $pdo->prepare('DELETE FROM app.item_details WHERE item_id = :id')->execute(['id' => $itemId]);
    $insert = $pdo->prepare('INSERT INTO app.item_details (item_id, position, name, value) VALUES (:id, :position, :name, :value)');
    foreach (array_values($details) as $index => $detail) {
        $insert->execute(['id' => $itemId, 'position' => $index + 1, 'name' => $detail['name'], 'value' => $detail['value']]);
    }
}

/** Every detail name already in use, for suggestions: the same name on every can keeps the cans comparable. */
function item_detail_names(PDO $pdo): array
{
    return $pdo->query('SELECT min(name) FROM app.item_details GROUP BY lower(name) ORDER BY 1')->fetchAll(PDO::FETCH_COLUMN);
}

/**
 * Clean the repeating detail rows of the item form. Pure: returns [rows of name/value, error or null].
 * Blank rows are dropped; a row needs both a name and a value; a name is used once.
 */
function validate_item_details(mixed $raw): array
{
    $rows = [];
    $seen = [];
    $error = null;
    foreach (is_array($raw) ? $raw : [] as $row) {
        if (!is_array($row)) {
            continue;
        }
        $name = mb_substr(trim((string) ($row['name'] ?? '')), 0, 60);
        $value = mb_substr(trim((string) ($row['value'] ?? '')), 0, 200);
        if ($name === '' && $value === '') {
            continue;
        }
        if ($name === '' || $value === '') {
            $error ??= 'Each detail needs both a name and a value.';
        } elseif (isset($seen[mb_strtolower($name)])) {
            $error ??= 'The detail "' . $name . '" is listed twice.';
        }
        $seen[mb_strtolower($name)] = true;
        $rows[] = ['name' => $name, 'value' => $value];
    }
    return [$rows, $error];
}

/**
 * What a purchase order line says about each item beyond its name, whoever the supplier is: the item's purchase
 * description on a line of its own, then manufacturer, their part number and the named details on one line —
 * "Manufacturer: Ball · Liner: BPA-NI · End: 202". item id => text; items with nothing recorded are absent.
 */
function item_details_texts(PDO $pdo, ?array $itemIds = null): array
{
    $where = '';
    $params = [];
    if ($itemIds !== null) {
        if ($itemIds === []) {
            return [];
        }
        $where = ' WHERE i.id IN (' . implode(', ', array_map('intval', $itemIds)) . ')';
    }
    $parts = [];
    foreach ($pdo->query('SELECT i.id, i.manufacturer, i.manufacturer_part_no FROM app.items i' . $where . ($where === '' ? ' WHERE' : ' AND') . ' (i.manufacturer IS NOT NULL OR i.manufacturer_part_no IS NOT NULL)') as $row) {
        if ($row['manufacturer'] !== null) { $parts[(int) $row['id']][] = 'Manufacturer: ' . $row['manufacturer']; }
        if ($row['manufacturer_part_no'] !== null) { $parts[(int) $row['id']][] = 'Part no.: ' . $row['manufacturer_part_no']; }
    }
    foreach ($pdo->query('SELECT d.item_id, d.name, d.value FROM app.item_details d JOIN app.items i ON i.id = d.item_id' . $where . ' ORDER BY d.item_id, d.position, d.id') as $row) {
        $parts[(int) $row['item_id']][] = $row['name'] . ': ' . $row['value'];
    }
    $texts = array_map(static fn(array $p): string => implode(' · ', $p), $parts);
    foreach ($pdo->query('SELECT i.id, i.purchase_description FROM app.items i' . $where . ($where === '' ? ' WHERE' : ' AND') . ' i.purchase_description IS NOT NULL') as $row) {
        $texts[(int) $row['id']] = $row['purchase_description'] . (isset($texts[(int) $row['id']]) ? "\n" . $texts[(int) $row['id']] : '');
    }
    return $texts;
}

function items_write_params(string $code, string $name, string $itemClass, string $baseUnitCode, bool $lotControlled, bool $catchWeight, ?int $shelfLifeDays,
    string $defaultReceiptStatus, string $consumptionMode, string $costingMethod, ?float $standardCostPerBase, ?float $reorderPointBase,
    ?float $minQtyBase, ?float $maxQtyBase, string $ttbMaterialCategory, ?int $unitsPerCase, ?string $notes, bool $active): array
{
    $num = static fn(?float $v, int $scale): ?string => $v === null ? null : number_format($v, $scale, '.', '');
    return [
        'code' => $code, 'name' => $name, 'item_class' => $itemClass, 'base_unit_code' => $baseUnitCode,
        'lot_controlled' => $lotControlled ? 't' : 'f', 'catch_weight' => $catchWeight ? 't' : 'f', 'shelf_life_days' => $shelfLifeDays,
        'default_receipt_status' => $defaultReceiptStatus, 'consumption_mode' => $consumptionMode, 'costing_method' => $costingMethod,
        'standard_cost_per_base' => $num($standardCostPerBase, 6), 'reorder_point_base' => $num($reorderPointBase, 4),
        'min_qty_base' => $num($minQtyBase, 4), 'max_qty_base' => $num($maxQtyBase, 4),
        'ttb_material_category' => $ttbMaterialCategory, 'units_per_case' => $unitsPerCase, 'notes' => $notes, 'active' => $active ? 't' : 'f',
    ];
}

function insert_item(PDO $pdo, string $code, string $name, string $itemClass, string $baseUnitCode, bool $lotControlled, bool $catchWeight, ?int $shelfLifeDays,
    string $defaultReceiptStatus, string $consumptionMode, string $costingMethod, ?float $standardCostPerBase, ?float $reorderPointBase,
    ?float $minQtyBase, ?float $maxQtyBase, string $ttbMaterialCategory, ?int $unitsPerCase, ?string $notes, bool $active): array
{
    $statement = $pdo->prepare(<<<'SQL'
        INSERT INTO app.items (code, name, item_class, base_unit_code, lot_controlled, catch_weight, shelf_life_days, default_receipt_status, consumption_mode,
            costing_method, standard_cost_per_base, reorder_point_base, min_qty_base, max_qty_base, ttb_material_category, units_per_case, notes, active)
        VALUES (:code, :name, :item_class, :base_unit_code, :lot_controlled, :catch_weight, :shelf_life_days, :default_receipt_status, :consumption_mode,
            :costing_method, :standard_cost_per_base, :reorder_point_base, :min_qty_base, :max_qty_base, :ttb_material_category, :units_per_case, :notes, :active)
        RETURNING id
    SQL);
    $statement->execute(items_write_params(...array_slice(func_get_args(), 1)));
    return find_item($pdo, (int) $statement->fetchColumn());
}

function update_item(PDO $pdo, int $id, string $code, string $name, string $itemClass, string $baseUnitCode, bool $lotControlled, bool $catchWeight, ?int $shelfLifeDays,
    string $defaultReceiptStatus, string $consumptionMode, string $costingMethod, ?float $standardCostPerBase, ?float $reorderPointBase,
    ?float $minQtyBase, ?float $maxQtyBase, string $ttbMaterialCategory, ?int $unitsPerCase, ?string $notes, bool $active): array
{
    $statement = $pdo->prepare(<<<'SQL'
        UPDATE app.items SET code = :code, name = :name, item_class = :item_class, base_unit_code = :base_unit_code, lot_controlled = :lot_controlled,
            catch_weight = :catch_weight, shelf_life_days = :shelf_life_days, default_receipt_status = :default_receipt_status,
            consumption_mode = :consumption_mode, costing_method = :costing_method, standard_cost_per_base = :standard_cost_per_base,
            reorder_point_base = :reorder_point_base, min_qty_base = :min_qty_base, max_qty_base = :max_qty_base,
            ttb_material_category = :ttb_material_category, units_per_case = :units_per_case, notes = :notes, active = :active
        WHERE id = :id
        RETURNING id
    SQL);
    $args = func_get_args();
    $statement->execute(['id' => $id] + items_write_params(...array_slice($args, 2)));
    if ($statement->fetchColumn() === false) {
        throw new RuntimeException('Item not found.');
    }
    return find_item($pdo, $id);
}

function find_item_units(PDO $pdo, int $itemId): array
{
    $statement = $pdo->prepare('SELECT id, item_id, unit_code, unit_name, to_base_factor, is_purchase_default FROM app.item_units WHERE item_id = :item_id ORDER BY unit_code');
    $statement->execute(['item_id' => $itemId]);
    return $statement->fetchAll();
}

function find_item_unit(PDO $pdo, int $id): ?array
{
    $statement = $pdo->prepare('SELECT id, item_id, unit_code, unit_name, to_base_factor, is_purchase_default FROM app.item_units WHERE id = :id');
    $statement->execute(['id' => $id]);
    $row = $statement->fetch();
    return $row === false ? null : $row;
}

function insert_item_unit(PDO $pdo, int $itemId, string $unitCode, string $unitName, float $toBaseFactor, bool $isPurchaseDefault): array
{
    $statement = $pdo->prepare(<<<'SQL'
        INSERT INTO app.item_units (item_id, unit_code, unit_name, to_base_factor, is_purchase_default)
        VALUES (:item_id, :unit_code, :unit_name, :to_base_factor, :is_purchase_default)
        RETURNING id, item_id, unit_code, unit_name, to_base_factor, is_purchase_default
    SQL);
    $statement->execute([
        'item_id' => $itemId, 'unit_code' => $unitCode, 'unit_name' => $unitName,
        'to_base_factor' => number_format($toBaseFactor, 8, '.', ''), 'is_purchase_default' => $isPurchaseDefault ? 't' : 'f',
    ]);
    return $statement->fetch();
}

function delete_item_unit(PDO $pdo, int $id): bool
{
    $statement = $pdo->prepare('DELETE FROM app.item_units WHERE id = :id');
    $statement->execute(['id' => $id]);
    return $statement->rowCount() > 0;
}

/** Suppliers that list the item (supplier_items joined to suppliers). */
function find_item_suppliers(PDO $pdo, int $itemId): array
{
    $statement = $pdo->prepare(<<<'SQL'
        SELECT si.id, si.supplier_id, s.name AS supplier_name, s.kind AS supplier_kind, s.active AS supplier_active, si.supplier_sku,
               si.item_id, si.purchase_unit_code, si.to_base_factor, si.last_price, si.quoted_on, si.lead_time_days, si.po_notes, si.active
        FROM app.supplier_items si JOIN app.suppliers s ON s.id = si.supplier_id
        WHERE si.item_id = :item_id ORDER BY s.name
    SQL);
    $statement->execute(['item_id' => $itemId]);
    return $statement->fetchAll();
}
