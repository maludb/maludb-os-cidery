<?php
declare(strict_types=1);

/**
 * Sidebar navigation, derived from the screen registry in docs/05-action-manifest.md.
 * Each item: screen id (nav id = nav-{screen}), label, canonical URL, slice number.
 * Features whose slice has not shipped render the stub page (html/stub.php).
 * `rights`: the item shows only to a person holding ANY of them (the same right its screen asks for); none = everyone.
 */
function navigation_groups(): array
{
    return [
        ['label' => 'Overview', 'icon' => 'feather-airplay', 'items' => [
            ['screen' => 'dashboard', 'label' => 'Dashboard', 'url' => '/', 'slice' => 0],
            ['screen' => 'ama', 'label' => 'Ask me anything', 'url' => '/ama/', 'slice' => 0],
            ['screen' => 'activity-list', 'label' => 'Activity', 'url' => '/activity/', 'slice' => 0, 'rights' => ['activity.read']],
        ]],
        ['label' => 'Purchasing', 'icon' => 'feather-clipboard', 'items' => [
            ['screen' => 'purchase-orders-list', 'label' => 'Purchase Orders', 'url' => '/purchase-orders/', 'slice' => 2, 'rights' => ['purchasing.read']],
            ['screen' => 'suppliers-list', 'label' => 'Vendors', 'url' => '/suppliers/', 'slice' => 1, 'rights' => ['purchasing.read']],
            ['screen' => 'items-list', 'label' => 'Items', 'url' => '/items/', 'slice' => 1, 'rights' => ['purchasing.read']],
            ['screen' => 'item-classes-list', 'label' => 'Item classes', 'url' => '/item-classes/', 'slice' => 1, 'rights' => ['purchasing.read']],
        ]],
        ['label' => 'Receiving', 'icon' => 'feather-truck', 'items' => [
            ['screen' => 'receipts-list', 'label' => 'Receipts', 'url' => '/receipts/', 'slice' => 2, 'rights' => ['receiving.read']],
            ['screen' => 'lots-list', 'label' => 'Lots', 'url' => '/lots/', 'slice' => 2, 'rights' => ['receiving.read']],
            ['screen' => 'receipts-projected', 'label' => 'Projected', 'url' => '/receipts/projected', 'slice' => 2, 'rights' => ['receiving.read']],
        ]],
        ['label' => 'Inventory', 'icon' => 'feather-package', 'items' => [
            ['screen' => 'inventory-materials', 'label' => 'Materials', 'url' => '/inventory/materials', 'slice' => 3, 'rights' => ['inventory.read']],
            ['screen' => 'inventory-finished', 'label' => 'Finished product', 'url' => '/inventory/finished', 'slice' => 3, 'rights' => ['inventory.read']],
            ['screen' => 'inventory-movements', 'label' => 'Movements', 'url' => '/inventory/movements', 'slice' => 3, 'rights' => ['inventory.read']],
            ['screen' => 'reorder-list', 'label' => 'Reorder', 'url' => '/inventory/reorder', 'slice' => 3, 'rights' => ['inventory.read']],
            ['screen' => 'rack-board', 'label' => 'Rack board', 'url' => '/racks/', 'slice' => 3, 'rights' => ['inventory.read']],
            ['screen' => 'tank-view', 'label' => 'Tank view', 'url' => '/tanks/', 'slice' => 3, 'rights' => ['inventory.read']],
            ['screen' => 'transfers-list', 'label' => 'Transfers', 'url' => '/transfers/', 'slice' => 3, 'rights' => ['inventory.read']],
            ['screen' => 'adjustments-list', 'label' => 'Adjustments', 'url' => '/adjustments/', 'slice' => 3, 'rights' => ['inventory.read']],
            ['screen' => 'counts-list', 'label' => 'Counts', 'url' => '/counts/', 'slice' => 3, 'rights' => ['inventory.read']],
        ]],
        ['label' => 'Products', 'icon' => 'feather-book-open', 'items' => [
            ['screen' => 'products-list', 'label' => 'Products and recipes', 'url' => '/products/', 'slice' => 4, 'rights' => ['processing.read']],
            ['screen' => 'packaging-configs-list', 'label' => 'Packaging configurations', 'url' => '/packaging-configs/', 'slice' => 4, 'rights' => ['packaging.read']],
            ['screen' => 'standard-costs-list', 'label' => 'Standard costs', 'url' => '/standard-costs/', 'slice' => 4, 'rights' => ['processing.read']],
            ['screen' => 'approvals-list', 'label' => 'Approvals', 'url' => '/approvals/', 'slice' => 4, 'rights' => ['compliance.read']],
        ]],
        ['label' => 'Production', 'icon' => 'feather-droplet', 'items' => [
            ['screen' => 'production-orders-list', 'label' => 'Production orders', 'url' => '/production-orders/', 'slice' => 5, 'rights' => ['processing.read']],
            ['screen' => 'equipment-schedule', 'label' => 'Equipment schedule', 'url' => '/schedule/', 'slice' => 13, 'rights' => ['processing.read']],
            ['screen' => 'press-runs-list', 'label' => 'Press runs', 'url' => '/press-runs/', 'slice' => 6, 'rights' => ['processing.read']],
            ['screen' => 'tank-board', 'label' => 'Tank board', 'url' => '/tank-board/', 'slice' => 6, 'rights' => ['processing.read']],
            ['screen' => 'batches-list', 'label' => 'Batches', 'url' => '/batches/', 'slice' => 6, 'rights' => ['processing.read']],
        ]],
        ['label' => 'Packaging', 'icon' => 'feather-box', 'items' => [
            ['screen' => 'packaging-runs-list', 'label' => 'Packaging runs', 'url' => '/packaging-runs/', 'slice' => 7, 'rights' => ['packaging.read']],
            ['screen' => 'finished-lots-list', 'label' => 'Finished goods', 'url' => '/finished-lots/', 'slice' => 7, 'rights' => ['packaging.read']],
            ['screen' => 'kegs-list', 'label' => 'Kegs', 'url' => '/kegs/', 'slice' => 7, 'rights' => ['packaging.read']],
        ]],
        ['label' => 'Quality', 'icon' => 'feather-check-circle', 'items' => [
            ['screen' => 'lab-list', 'label' => 'Lab', 'url' => '/lab/', 'slice' => 8, 'rights' => ['quality.read']],
            ['screen' => 'sensory-list', 'label' => 'Sensory', 'url' => '/sensory/', 'slice' => 8, 'rights' => ['quality.read']],
            ['screen' => 'release-queue', 'label' => 'Release queue', 'url' => '/releases/', 'slice' => 8, 'rights' => ['quality.read']],
        ]],
        ['label' => 'Reports', 'icon' => 'feather-bar-chart-2', 'items' => [
            ['screen' => 'report-yields', 'label' => 'Yields', 'url' => '/reports/yields', 'slice' => 9, 'rights' => ['processing.read']],
            ['screen' => 'report-juice-yield', 'label' => 'Juice yield', 'url' => '/reports/juice-yield', 'slice' => 9, 'rights' => ['processing.read']],
            ['screen' => 'report-batch-costs', 'label' => 'Batch costs', 'url' => '/reports/batch-costs', 'slice' => 9, 'rights' => ['processing.read']],
            ['screen' => 'report-valuation', 'label' => 'Valuation', 'url' => '/reports/valuation', 'slice' => 9, 'rights' => ['reports.read']],
            ['screen' => 'report-orders', 'label' => 'Order history', 'url' => '/reports/orders', 'slice' => 12, 'rights' => ['sales.read']],
        ]],
        ['label' => 'Sales', 'icon' => 'feather-shopping-cart', 'items' => [
            ['screen' => 'orders-list', 'label' => 'Customer orders', 'url' => '/orders/', 'slice' => 12, 'rights' => ['sales.read']],
            ['screen' => 'orders-to-package', 'label' => 'Packaging queue', 'url' => '/orders/to-package', 'slice' => 12, 'rights' => ['sales.read', 'packaging.read']],
            ['screen' => 'standing-orders-list', 'label' => 'Standing orders', 'url' => '/orders/standing', 'slice' => 12, 'rights' => ['sales.read']],
            ['screen' => 'orders-import', 'label' => 'Import orders', 'url' => '/orders/import', 'slice' => 12, 'rights' => ['sales.write']],
        ]],
        ['label' => 'Planning', 'icon' => 'feather-trending-up', 'items' => [
            ['screen' => 'planning', 'label' => 'Projections', 'url' => '/planning/', 'slice' => 12, 'rights' => ['sales.read', 'processing.read', 'planning.read']],
            ['screen' => 'planning-production', 'label' => 'Suggested production', 'url' => '/planning/production', 'slice' => 12, 'rights' => ['processing.read']],
            ['screen' => 'planning-purchasing', 'label' => 'Suggested purchases', 'url' => '/planning/purchasing', 'slice' => 12, 'rights' => ['planning.read']],
            ['screen' => 'planning-forecast', 'label' => 'Forecast', 'url' => '/planning/forecast', 'slice' => 12, 'rights' => ['sales.read']],
        ]],
        ['label' => 'Compliance', 'icon' => 'feather-shield', 'items' => [
            ['screen' => 'customers-list', 'label' => 'Customers', 'url' => '/customers/', 'slice' => 10, 'rights' => ['sales.read']],
            ['screen' => 'removals-list', 'label' => 'Removals', 'url' => '/removals/', 'slice' => 10, 'rights' => ['shipping.read']],
            ['screen' => 'ttb-reports-list', 'label' => 'TTB reports', 'url' => '/ttb-reports/', 'slice' => 10, 'rights' => ['compliance.read']],
            ['screen' => 'trace', 'label' => 'Trace', 'url' => '/trace/', 'slice' => 10, 'rights' => ['compliance.read', 'quality.read']],
        ]],
        ['label' => 'Setup', 'icon' => 'feather-settings', 'items' => [
            ['screen' => 'premises-list', 'label' => 'Premises', 'url' => '/premises/', 'slice' => 1, 'rights' => ['setup.read']],
            ['screen' => 'locations-list', 'label' => 'Locations', 'url' => '/locations/', 'slice' => 1, 'rights' => ['setup.read']],
            ['screen' => 'vessels-list', 'label' => 'Vessels', 'url' => '/vessels/', 'slice' => 1, 'rights' => ['processing.read']],
            ['screen' => 'equipment-list', 'label' => 'Equipment', 'url' => '/equipment/', 'slice' => 13, 'rights' => ['processing.read']],
            ['screen' => 'stages-list', 'label' => 'Stages', 'url' => '/stages/', 'slice' => 4, 'rights' => ['processing.read']],
            ['screen' => 'units-list', 'label' => 'Units', 'url' => '/units/', 'slice' => 1, 'rights' => ['setup.read']],
            ['screen' => 'reason-codes-list', 'label' => 'Reason codes', 'url' => '/reason-codes/', 'slice' => 1, 'rights' => ['setup.read']],
            ['screen' => 'users-list', 'label' => 'Users', 'url' => '/users/', 'slice' => 1, 'rights' => ['cidery.admin']],
            ['screen' => 'settings-client', 'label' => 'Organization', 'url' => '/settings/client', 'slice' => 1, 'rights' => ['cidery.admin']],
            ['screen' => 'settings-mcp-tokens', 'label' => 'AI access tokens', 'url' => '/settings/mcp-tokens', 'slice' => 11, 'rights' => ['cidery.admin']],
        ]],
    ];
}

/** The groups and items this user may open; a group with nothing left is dropped. */
function navigation_for(?array $user): array
{
    $groups = [];
    foreach (navigation_groups() as $group) {
        $group['items'] = array_values(array_filter($group['items'], static fn(array $item): bool
            => !isset($item['rights']) || ($user !== null && user_has_right($user, ...$item['rights']))));
        if ($group['items'] !== []) {
            $groups[] = $group;
        }
    }
    return $groups;
}

/** Look up a navigation item by its canonical URL (used by the stub router). */
function navigation_item_for_path(string $path): ?array
{
    $path = rtrim($path, '/') . '/';
    foreach (navigation_groups() as $group) {
        foreach ($group['items'] as $item) {
            if (rtrim($item['url'], '/') . '/' === $path) {
                return $item + ['group' => $group['label']];
            }
        }
    }
    return null;
}
