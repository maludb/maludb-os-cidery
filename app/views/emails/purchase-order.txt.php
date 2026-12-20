<?php /** @var array $order  @var string $client  @var string $message  @var array $sender  @var string $file */
$revision = (int) ($order['revision'] ?? 0); ?>
Hello,

Please find attached purchase order <?= $order['number'] ?><?= $revision > 0 ? ' (revision ' . $revision . ', which replaces earlier copies)' : '' ?> from <?= $client ?>.
<?php if (trim($message) !== ''): ?>

<?= trim($message) ?>

<?php endif; ?>

Reply to this email with any questions.

<?= $sender['display_name'] ?? '' ?>

<?= $client ?>

