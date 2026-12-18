<?php
declare(strict_types=1);

/**
 * The accounting outbox's API (docs/23-accounting-outbox.md): what a connector — the Cidery accounting agent's — reads
 * the events with and writes each ledger's answer back through. A bearer token (app.accounting_tokens, minted by
 * scripts/accounting-token.php) is the only way in; no session, no cookie, JSON both ways.
 */

function accounting_api_answer(int $status, array $body): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

function accounting_api_error(int $status, string $code, string $message, array $extra = []): never
{
    accounting_api_answer($status, ['error' => ['code' => $code, 'message' => $message] + $extra]);
}

/** The token this request carries, or a 401. Ends the browser session bootstrap opened: this caller is not a person. */
function accounting_api_begin(string ...$methods): array
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
    header_remove('Set-Cookie');
    set_exception_handler(static function (Throwable $exception): void {
        error_log(sprintf('accounting api: [%s] %s in %s:%d', get_class($exception), $exception->getMessage(), $exception->getFile(), $exception->getLine()));
        accounting_api_error(500, 'server_error', 'Something went wrong. The error has been logged.');
    });
    $header = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    $token = preg_match('/^Bearer\s+(\S+)$/i', $header, $m) ? accounting_token_use(db(), $m[1]) : null;
    if ($token === null) {
        header('WWW-Authenticate: Bearer');
        accounting_api_error(401, 'unauthorized', 'Send a live accounting token as "Authorization: Bearer …".');
    }
    if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', $methods, true)) {
        header('Allow: ' . implode(', ', $methods));
        accounting_api_error(405, 'method_not_allowed', 'This path answers ' . implode(' and ', $methods) . '.');
    }
    $GLOBALS['__accounting_token'] = $token;
    return $token;
}

/** The JSON object a POST carries ({} when it carries nothing). */
function accounting_api_input(): array
{
    $raw = (string) file_get_contents('php://input');
    if (trim($raw) === '') {
        return [];
    }
    $body = json_decode($raw, true);
    if (!is_array($body) || array_is_list($body) && $body !== []) {
        accounting_api_error(400, 'bad_request', 'The body must be a JSON object.');
    }
    return $body;
}

/** A text field of the body: trimmed, at most $max characters, null when absent or empty. */
function accounting_api_text(array $body, string $field, int $max): ?string
{
    $value = $body[$field] ?? null;
    if ($value === null || (!is_string($value) && !is_int($value))) {
        return null;
    }
    $value = trim((string) $value);
    return $value === '' ? null : mb_substr($value, 0, $max);
}
