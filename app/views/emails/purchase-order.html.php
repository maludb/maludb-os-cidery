<?php /** @var array $order  @var string $client  @var string $message  @var array $sender  @var string $file */
$revision = (int) ($order['revision'] ?? 0); ?>
<p>Hello,</p>
<p>Please find attached purchase order <strong><?= e($order['number']) ?></strong><?= $revision > 0 ? ' (revision ' . e($revision) . ', which replaces earlier copies)' : '' ?> from <?= e($client) ?>.</p>
<?php if (trim($message) !== ''): ?><p><?= nl2br(e(trim($message))) ?></p><?php endif; ?>
<p>Reply to this email with any questions.</p>
<p><?= e($sender['display_name'] ?? '') ?><br /><?= e($client) ?></p>
