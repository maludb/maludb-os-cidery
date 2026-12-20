<?php /** @var array $result  @var array $lots  @var array $query  @var string $kind
 * On hand, one row an item (find_inventory_items_on_hand); under each row, closed until the row is clicked, the lots
 * that make up its quantity with the receipt and purchase order each came in on (find_inventory_lots_by_item).
 * Unit cost is shown twice: without the shipping its receipt took from the purchase order, and with it (the cost the
 * lot is valued at; db/041). An item's are the averages of what is on hand. */
$meta = INVENTORY_KINDS[$kind];
$rowsHtml = '';
foreach ($result['rows'] as $row) {
    $rowsHtml .= view('inventory/partials/row.php', ['item' => $row, 'lots' => $lots[(int) $row['item_id']] ?? [], 'open' => ($query['q'] ?? '') !== '' || count($result['rows']) === 1]);
}
echo view('shared/list-card.php', [
    'screen' => $meta['screen'], 'title' => $meta['title'] . ' on hand', 'url' => '/inventory/' . $kind, 'query' => $query, 'paging' => $result, 'rowsHtml' => $rowsHtml,
    'emptyMessage' => $meta['empty'],
    'columns' => [
        ['key' => 'item', 'label' => 'Item', 'sort' => 'item_name'],
        ['key' => 'lots', 'label' => 'Lots', 'sort' => 'lots'],
        ['key' => 'on-hand', 'label' => 'On hand', 'sort' => 'qty_on_hand'],
        ['key' => 'allocated', 'label' => 'Allocated'],
        ['key' => 'available', 'label' => 'Available'],
        ['key' => 'expires', 'label' => 'Earliest expiry', 'sort' => 'expires_on'],
        ['key' => 'unit-cost', 'label' => 'Unit cost', 'class' => 'text-end'],
        ['key' => 'unit-cost-shipped', 'label' => 'With shipping', 'class' => 'text-end'],
        ['key' => 'value', 'label' => 'Value', 'class' => 'text-end'],
    ],
]);
