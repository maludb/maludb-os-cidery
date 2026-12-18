<?php
declare(strict_types=1);
/** GET /api/v1/accounting/whoami — the token, the client it speaks for, and how the outbox stands. */
require_once dirname(__DIR__, 4) . '/app/bootstrap.php';
require_once dirname(__DIR__, 4) . '/app/accounting_api.php';
$token = accounting_api_begin('GET');
$settings = client_settings();
accounting_api_answer(200, [
    'application' => os_app_key(), 'client' => $settings['client_name'] ?? config('app.name'),
    'token' => ['id' => $token['id'], 'label' => $token['label']],
    'currency' => accounting_currency(), 'timezone' => $settings['timezone'] ?? config('app.timezone'),
    'payload_version' => ACCOUNTING_PAYLOAD_VERSION,
    'outbox' => accounting_outbox_summary(db()),
]);
