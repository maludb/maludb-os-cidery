<?php /** @var array $result  @var array $query  @var bool $canEdit */
$actions = list_search('stages-list', '/stages/', $query['q'], 'Search stages')
    . ($canEdit ? nav_button('stages-list-add-btn', '/stages/new', 'Add Stage') : '');
?>
<?= view('shared/page-header.php', ['title' => 'Stages', 'screen' => 'stages-list', 'crumbs' => ['Setup' => null, 'Stages' => null], 'actionsHtml' => $actions]) ?>
<div class="main-content" id="stages-list-content">
    <div class="row">
        <?= view('stages/partials/table.php', ['result' => $result, 'query' => $query, 'canEdit' => $canEdit]) ?>
    </div>
</div>
