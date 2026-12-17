<?php
declare(strict_types=1);

/**
 * The General Ledger's application API, from Cidery's side (the ledger's docs/gl-application-api.md).
 *
 * Configured by GL_API_URL (http://127.0.0.1:8184/api/v1) and GL_API_TOKEN (minted in the ledger under Settings →
 * Applications). Unconfigured = every function here is a quiet no-op: Cidery runs without a ledger.
 *
 * A supplier is the ledger's vendor "supplier:<id>", a customer its customer "customer:<id>". They are sent after
 * Cidery's own save has committed: the ledger being down never stops work here — the record keeps the ledger's
 * sentence (gl_sync_error) and is sent again from its page or by scripts/gl-sync-parties.php.
 */

function gl_enabled(): bool
{
    return (string) config('gl.api_url', '') !== '' && (string) config('gl.api_token', '') !== '';
}

/**
 * One call. Answers ['status' => int, 'body' => ?array] or null when the ledger is unconfigured or unreachable.
 * $path is relative to GL_API_URL ("vendors", "journal-entries/reverse").
 */
function gl_call(string $method, string $path, ?array $body = null, int $timeout = 6): ?array
{
    if (!gl_enabled()) {
        return null;
    }
    $ch = curl_init(rtrim((string) config('gl.api_url'), '/') . '/' . ltrim($path, '/'));
    $headers = ['Authorization: Bearer ' . (string) config('gl.api_token'), 'Accept: application/json', 'X-Request-Id: ' . request_id()];
    $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 2, CURLOPT_TIMEOUT => $timeout, CURLOPT_CUSTOMREQUEST => $method];
    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
        $opts[CURLOPT_POSTFIELDS] = json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
    $opts[CURLOPT_HTTPHEADER] = $headers;
    curl_setopt_array($ch, $opts);
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($raw === false || $status === 0) {
        error_log('gl_call: the General Ledger did not answer ' . $method . ' ' . $path);
        return null;
    }
    $decoded = json_decode((string) $raw, true);
    return ['status' => $status, 'body' => is_array($decoded) ? $decoded : null];
}

/** The sentence of a refusal, for a person. */
function gl_error_message(?array $answer): string
{
    if ($answer === null) {
        return 'The General Ledger did not answer.';
    }
    $message = (string) ($answer['body']['error']['message'] ?? '');
    return $message !== '' ? mb_substr($message, 0, 300) : 'The General Ledger refused it (' . $answer['status'] . ').';
}

const GL_PARTIES = [
    'supplier' => ['table' => 'app.suppliers', 'column' => 'gl_vendor_id', 'path' => 'vendors', 'record' => 'vendor', 'address' => 'remit_address'],
    'customer' => ['table' => 'app.customers', 'column' => 'gl_customer_id', 'path' => 'customers', 'record' => 'customer', 'address' => 'billing_address'],
];

/**
 * Send a supplier (the ledger's vendor) or a customer to the General Ledger and record its answer on the row.
 * Name and active state always follow Cidery; email, phone and address are sent when Cidery has them (an empty one
 * here leaves the ledger's alone). True when the ledger agreed; false when unconfigured, unreachable or refused —
 * never an exception: the caller's own save has already committed.
 */
function gl_sync_party(PDO $pdo, string $kind, int $id): bool
{
    if (!gl_enabled()) {
        return false;
    }
    $cfg = GL_PARTIES[$kind];
    try {
        $statement = $pdo->prepare('SELECT id, name, email, phone, address, active FROM ' . $cfg['table'] . ' WHERE id = :id');
        $statement->execute(['id' => $id]);
        $row = $statement->fetch();
        if ($row === false) {
            return false;
        }
        $body = ['external_ref' => $kind . ':' . $id, 'name' => mb_substr((string) $row['name'], 0, 120), 'archived' => !$row['active']];
        foreach (['email' => 'email', 'phone' => 'phone', 'address' => $cfg['address']] as $ours => $theirs) {
            if (trim((string) ($row[$ours] ?? '')) !== '') {
                $body[$theirs] = trim((string) $row[$ours]);
            }
        }
        $answer = gl_call('POST', $cfg['path'], $body);
        $ledgerId = $answer['body'][$cfg['record']]['id'] ?? null;
        if ($answer !== null && in_array($answer['status'], [200, 201], true) && $ledgerId !== null) {
            $warning = isset($answer['body']['warnings'][0]) ? mb_substr((string) $answer['body']['warnings'][0], 0, 300) : null;
            $pdo->prepare('UPDATE ' . $cfg['table'] . ' SET ' . $cfg['column'] . ' = :gl, gl_synced_at = now(), gl_sync_error = :warning WHERE id = :id')
                ->execute(['gl' => (int) $ledgerId, 'warning' => $warning, 'id' => $id]);
            return true;
        }
        $pdo->prepare('UPDATE ' . $cfg['table'] . ' SET gl_sync_error = :error WHERE id = :id')->execute(['error' => gl_error_message($answer), 'id' => $id]);
    } catch (Throwable $exception) {
        error_log('gl_sync_party(' . $kind . ' ' . $id . '): ' . $exception->getMessage());
    }
    return false;
}

/** A supplier or customer deleted here for good: its record in the ledger is archived (the ledger keeps its history). */
function gl_archive_deleted_party(string $kind, int $id): void
{
    if (!gl_enabled()) {
        return;
    }
    try {
        $answer = gl_call('POST', GL_PARTIES[$kind]['path'], ['external_ref' => $kind . ':' . $id, 'archived' => true]);
        if ($answer === null || !in_array($answer['status'], [200, 201, 404, 422], true)) {
            error_log('gl_archive_deleted_party(' . $kind . ' ' . $id . '): ' . gl_error_message($answer));
        }
    } catch (Throwable $exception) {
        error_log('gl_archive_deleted_party(' . $kind . ' ' . $id . '): ' . $exception->getMessage());
    }
}

/**
 * The summary fact a supplier's or customer's page shows: the ledger's id when linked, the ledger's sentence when not,
 * and (for someone who may edit) the button that sends it again. Empty when no ledger is configured.
 */
function gl_party_fact(string $kind, array $row, bool $canEdit): string
{
    if (!gl_enabled()) {
        return '';
    }
    $cfg = GL_PARTIES[$kind];
    $id = (int) $row['id'];
    $screen = $kind . '-view';
    $ledgerId = $row[$cfg['column']] ?? null;
    $error = trim((string) ($row['gl_sync_error'] ?? ''));
    if ($ledgerId !== null && $error === '') {
        $state = '<span id="' . $screen . '-gl-state">' . e(ucfirst($cfg['record'])) . ' ' . e((int) $ledgerId) . '</span>';
    } elseif ($ledgerId !== null) {
        $state = '<span id="' . $screen . '-gl-state" class="text-warning" title="' . e($error) . '">' . e(ucfirst($cfg['record'])) . ' ' . e((int) $ledgerId) . ' <i class="feather-alert-triangle"></i></span>';
    } else {
        $state = '<span id="' . $screen . '-gl-state" class="text-danger" title="' . e($error) . '">Not sent</span>';
    }
    $button = '';
    if ($canEdit && ($ledgerId === null || $error !== '')) {
        $button = '<button type="button" class="btn btn-sm btn-light-brand" id="' . $screen . '-gl-sync-btn" hx-post="/' . $kind . 's/' . $id . '/gl-sync" hx-target="#page-content" hx-swap="innerHTML"><i class="feather-refresh-cw me-1"></i><span>Send again</span></button>';
    }
    return '<div class="hstack gap-2" id="' . $screen . '-gl"><span class="text-muted fw-medium hstack gap-2"><i class="feather-book-open"></i>General Ledger</span>' . $state . $button . '</div>';
}
