<?php /** @var array $result  @var array $query  @var bool $canEdit */
$rowsHtml = '';
foreach ($result['rows'] as $row) {
    $rowsHtml .= view('stages/partials/row.php', ['stage' => $row, 'canEdit' => $canEdit]);
}
echo view('shared/list-card.php', [
    'screen' => 'stages-list', 'title' => 'Stages', 'url' => '/stages/', 'query' => $query, 'paging' => $result, 'rowsHtml' => $rowsHtml,
    'emptyMessage' => 'No stages match.',
    'columns' => [
        ['key' => 'order', 'label' => 'Order', 'sort' => 'display_order'],
        ['key' => 'code', 'label' => 'Code', 'sort' => 'code'],
        ['key' => 'name', 'label' => 'Name', 'sort' => 'name'],
        ['key' => 'recipes', 'label' => 'Recipes'],
        ['key' => 'batches', 'label' => 'Batches now'],
        ['key' => 'active', 'label' => 'Active'],
        ['key' => 'origin', 'label' => 'Origin'],
        ['key' => 'actions', 'label' => 'Actions', 'class' => 'text-end'],
    ],
]);
