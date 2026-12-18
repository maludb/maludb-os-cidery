<?php /** @var mixed $qty  @var ?string $unit  @var array $errors  @var ?string $planned */
// The yeast quantity row of the pitch form; re-rendered (html/batches/yeast-qty.php) when the yeast lot, recipe or production order changes.
$help = 'In the yeast item\'s base unit.' . (($planned ?? null) !== null ? ' Filled in from the ' . $planned . '; change it if you pitch a different amount.' : '');
?>
<?= form_input('batch-form', 'yeast_qty', 'Yeast quantity', $qty ?? '', $errors ?? [], ['type' => 'number', 'step' => 'any', 'min' => '0', 'required' => true, 'icon' => 'feather-hash', 'suffix' => $unit ?? 'base unit', 'help' => $help]) ?>
