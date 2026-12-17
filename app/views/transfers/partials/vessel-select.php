<?php /** @var array $vesselOptions  id => label, the tanks at the chosen destination  @var mixed $selected  @var array $errors  @var bool $oob
 * "Into tank" on the transfer form. A destination without tanks shows nothing, but keeps the row so a later choice
 * of destination has something to replace. */
$oob = !empty($oob);
if ($vesselOptions === [] && !isset($errors['to_vessel'])) {
    echo '<div id="transfer-form-field-to-vessel-row"' . ($oob ? ' hx-swap-oob="true"' : '') . '></div>';
    return;
}
$html = form_select('transfer-form', 'to_vessel', 'Into tank', $vesselOptions, $selected, $errors, [
    'name' => 'to_vessel_id', 'blank' => 'Not into a tank',
    'help' => 'Optional. Puts the liquid in this tank at the destination, so the tank board shows it. One line, one lot.',
]);
echo $oob ? preg_replace('/id="transfer-form-field-to-vessel-row"/', 'id="transfer-form-field-to-vessel-row" hx-swap-oob="true"', $html, 1) : $html;
