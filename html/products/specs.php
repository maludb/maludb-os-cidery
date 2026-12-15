<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/features/products/queries.php';
require_once dirname(__DIR__, 2) . '/app/features/specs/queries.php';

$user = require_right('quality.read');
$pdo = db();
$id = request_integer('id') ?? not_found('That product does not exist.');
$product = find_product($pdo, $id) ?? not_found('That product does not exist.');
log_screen_entered('specs-list', 'product', $id, $product['name']);
render_screen('Specs for ' . $product['name'], 'specs-list', view('specs/page.php', [
    'product' => $product, 'specs' => find_specs($pdo, $id), 'canEdit' => user_has_right($user, 'quality.write'),
]), 'product', $id);
