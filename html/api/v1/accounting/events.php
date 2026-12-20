<?php
declare(strict_types=1);
/**
 * The outbox's events (docs/23-accounting-outbox.md).
 *   GET  /api/v1/accounting/events?status=pending&kind=journal&after=<id>&limit=100    in the order they happened (kind: party, journal, bill, invoice)
 *   GET  /api/v1/accounting/events/{id}
 *   POST /api/v1/accounting/events/{id}/delivered   {ledger, record_id, record_type?, url?}   the ledger has it
 *   POST /api/v1/accounting/events/{id}/failed      {error, final?}                           an attempt failed; final = give up until a person decides
 *   POST /api/v1/accounting/events/{id}/requeue     {note?}                                   a failed or skipped event is pending again
 *   POST /api/v1/accounting/events/{id}/skip        {reason}                                  decided not to send
 * An event itself never changes; these change only where it stands with the ledger.
 */
require_once dirname(__DIR__, 4) . '/app/bootstrap.php';
require_once dirname(__DIR__, 4) . '/app/accounting_api.php';
$id = request_integer('id');
$verb = (string) ($_GET['verb'] ?? '');
$token = accounting_api_begin($verb === '' ? 'GET' : 'POST');
$pdo = db();

if ($verb === '') {
    if ($id !== null) {
        $row = find_accounting_event($pdo, $id) ?? accounting_api_error(404, 'not_found', 'There is no event ' . $id . '.');
        accounting_api_answer(200, ['event' => accounting_event_shape($row)]);
    }
    $status = isset($_GET['status']) && $_GET['status'] !== '' ? (string) $_GET['status'] : null;
    if ($status !== null && !in_array($status, ['pending', 'delivered', 'failed', 'skipped'], true)) {
        accounting_api_error(422, 'invalid', 'status is pending, delivered, failed or skipped.', ['field' => 'status']);
    }
    $kind = isset($_GET['kind']) && $_GET['kind'] !== '' ? (string) $_GET['kind'] : null;
    if ($kind !== null && !in_array($kind, ['party', 'journal', 'bill', 'invoice'], true)) {
        accounting_api_error(422, 'invalid', 'kind is party, journal, bill or invoice.', ['field' => 'kind']);
    }
    $limit = max(1, min(500, (int) ($_GET['limit'] ?? 100)));
    $rows = find_accounting_events($pdo, $status, $kind, max(0, (int) ($_GET['after'] ?? 0)), $limit + 1);
    $more = count($rows) > $limit;
    $rows = array_slice($rows, 0, $limit);
    accounting_api_answer(200, ['events' => array_map('accounting_event_shape', $rows), 'next_after' => $more ? (int) end($rows)['id'] : null]);
}

if ($id === null) {
    accounting_api_error(404, 'not_found', 'Name the event: /api/v1/accounting/events/{id}/' . $verb . '.');
}
$body = accounting_api_input();
$pdo->beginTransaction();
$row = find_accounting_event($pdo, $id, true);
if ($row === null) {
    $pdo->rollBack();
    accounting_api_error(404, 'not_found', 'There is no event ' . $id . '.');
}
$refuse = static function (int $status, string $code, string $message, array $extra = []) use ($pdo): never {
    $pdo->rollBack();
    accounting_api_error($status, $code, $message, $extra);
};
$was = $row['status'];
$set = [];
switch ($verb) {
    case 'delivered':
        $ledger = accounting_api_text($body, 'ledger', 60) ?? $refuse(422, 'invalid', 'Say which ledger took it (ledger).', ['field' => 'ledger']);
        $recordId = accounting_api_text($body, 'record_id', 120) ?? $refuse(422, 'invalid', 'Give the ledger\'s id for the record (record_id).', ['field' => 'record_id']);
        if ($was === 'delivered') {
            if ($row['ledger'] === $ledger && $row['ledger_record_id'] === $recordId) {
                $pdo->rollBack();
                accounting_api_answer(200, ['event' => accounting_event_shape($row), 'unchanged' => true]);
            }
            $refuse(409, 'already_delivered', 'Event ' . $row['event_key'] . ' is already in ' . $row['ledger'] . ' as ' . $row['ledger_record_id'] . '.',
                ['ledger' => $row['ledger'], 'record_id' => $row['ledger_record_id']]);
        }
        if ($was === 'skipped') {
            $refuse(409, 'skipped', 'Event ' . $row['event_key'] . ' was skipped; requeue it first.');
        }
        $set = ['status' => 'delivered', 'ledger' => $ledger, 'ledger_record_id' => $recordId, 'ledger_record_type' => accounting_api_text($body, 'record_type', 60),
            'ledger_url' => accounting_api_text($body, 'url', 500), 'delivered_at' => 'now', 'last_error' => null, 'attempts' => (int) $row['attempts'] + 1, 'last_attempt_at' => 'now'];
        break;
    case 'failed':
        $error = accounting_api_text($body, 'error', 1000) ?? $refuse(422, 'invalid', 'Say what went wrong (error).', ['field' => 'error']);
        if ($was === 'delivered' || $was === 'skipped') {
            $refuse(409, $was === 'delivered' ? 'already_delivered' : 'skipped', 'Event ' . $row['event_key'] . ' is ' . $was . '.');
        }
        $set = ['status' => !empty($body['final']) ? 'failed' : 'pending', 'last_error' => $error, 'attempts' => (int) $row['attempts'] + 1, 'last_attempt_at' => 'now'];
        break;
    case 'requeue':
        if ($was !== 'failed' && $was !== 'skipped') {
            $refuse(409, 'not_open', 'Only a failed or skipped event is requeued; ' . $row['event_key'] . ' is ' . $was . '.');
        }
        $set = ['status' => 'pending', 'note' => accounting_api_text($body, 'note', 500)];
        break;
    case 'skip':
        $reason = accounting_api_text($body, 'reason', 500) ?? $refuse(422, 'invalid', 'Say why it is not sent (reason).', ['field' => 'reason']);
        if ($was === 'delivered') {
            $refuse(409, 'already_delivered', 'Event ' . $row['event_key'] . ' is already in ' . $row['ledger'] . '.');
        }
        if ($was === 'skipped') {
            $pdo->rollBack();
            accounting_api_answer(200, ['event' => accounting_event_shape($row), 'unchanged' => true]);
        }
        $set = ['status' => 'skipped', 'note' => $reason];
        break;
    default:
        $refuse(404, 'not_found', 'An event is delivered, failed, requeued or skipped.');
}
$assign = [];
$params = ['id' => $id, 'token' => $token['id']];
foreach ($set as $column => $value) {
    if ($value === 'now' && in_array($column, ['delivered_at', 'last_attempt_at'], true)) {
        $assign[] = $column . ' = now()';
        continue;
    }
    $assign[] = $column . ' = :' . $column;
    $params[$column] = $value;
}
$pdo->prepare('UPDATE app.accounting_event_deliveries SET ' . implode(', ', $assign) . ', token_id = :token WHERE event_id = :id')->execute($params);
// The decisions and the dead ends are a person's to read later; a plain delivery is in the delivery row itself.
if ($verb !== 'delivered' && !($verb === 'failed' && $set['status'] === 'pending')) {
    log_activity($pdo, 'accounting_event_' . ($verb === 'failed' ? 'failed' : ($verb === 'skip' ? 'skipped' : 'requeued')), 'accounting_event', $id, $row['event_key'],
        ['status' => $was], ['status' => $set['status']], array_filter(['error' => $set['last_error'] ?? null, 'note' => $set['note'] ?? null]),
        null, 'api', null, 'Accounting connector (' . $token['label'] . ')');
}
$pdo->commit();
accounting_api_answer(200, ['event' => accounting_event_shape(find_accounting_event($pdo, $id))]);
