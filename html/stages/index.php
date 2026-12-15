<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/features/stages/queries.php';

$user = require_right('processing.read');
$query = list_params('display_order');
$result = find_stages(db(), $query['q'], $query['sort'], $query['page']);
$data = ['result' => $result, 'query' => ['q' => $query['q'], 'sort' => $query['sort']], 'canEdit' => user_has_right($user, 'processing.write')];

if (is_results_request('stages-list-results')) {
    header('Vary: HX-Request');
    echo view('stages/partials/table.php', $data);
    exit;
}
log_screen_entered('stages-list');
render_screen('Stages', 'stages-list', view('stages/page.php', $data));
