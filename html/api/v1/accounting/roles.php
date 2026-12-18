<?php
declare(strict_types=1);
/**
 * GET /api/v1/accounting/roles — every account role an event can name (the connector maps each to an account of the
 * ledger it serves), whether any event has named it yet, and which inventory role each item class is kept in.
 */
require_once dirname(__DIR__, 4) . '/app/bootstrap.php';
require_once dirname(__DIR__, 4) . '/app/accounting_api.php';
accounting_api_begin('GET');
$pdo = db();
$roles = $pdo->query(<<<'SQL'
    SELECT r.code, r.name, r.account_type, r.is_inventory, r.suggested_code, r.description,
           EXISTS (SELECT 1 FROM app.accounting_events e, jsonb_array_elements(e.payload->'lines') l WHERE e.kind = 'journal' AND l->>'role' = r.code) AS used
    FROM app.accounting_roles r ORDER BY r.display_order, r.code
SQL)->fetchAll();
$classes = $pdo->query('SELECT code, name, inventory_role, active FROM app.item_classes ORDER BY display_order, name')->fetchAll();
accounting_api_answer(200, [
    'roles' => array_map(static fn(array $r): array => ['role' => $r['code'], 'name' => $r['name'], 'account_type' => $r['account_type'],
        'is_inventory' => (bool) $r['is_inventory'], 'suggested_code' => $r['suggested_code'], 'description' => $r['description'], 'used' => (bool) $r['used']], $roles),
    'item_classes' => array_map(static fn(array $c): array => ['code' => $c['code'], 'name' => $c['name'], 'inventory_role' => $c['inventory_role'], 'active' => (bool) $c['active']], $classes),
]);
