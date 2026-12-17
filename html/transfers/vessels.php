<?php
declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/app/bootstrap.php';
require_once dirname(__DIR__, 2) . '/app/features/transfers/queries.php';

// Pattern A fragment: the "Into tank" select for the chosen destination.
$user = require_right('inventory.write');
echo view('transfers/partials/vessel-select.php', ['vesselOptions' => transfer_vessel_options(db(), request_integer('to_location_id')), 'selected' => '', 'errors' => []]);
