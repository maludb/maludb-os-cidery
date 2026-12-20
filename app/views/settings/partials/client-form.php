<?php /** @var array $settings  @var array $errors  @var PDO $pdo */
$p = 'settings-client';
$volumeUnits = settings_unit_options($pdo, 'volume', true);
$massUnits = settings_unit_options($pdo, 'mass');
$zones = array_combine(DateTimeZone::listIdentifiers(), DateTimeZone::listIdentifiers());
?>
<form id="settings-client" method="post" action="/settings/client/save" enctype="multipart/form-data" hx-post="/settings/client/save" hx-encoding="multipart/form-data" hx-target="#page-content" hx-swap="innerHTML">
    <?= csrf_field() ?>
    <div class="row"><div class="col-lg-12">
        <div class="card" id="settings-client-card">
            <div class="card-body">
                <div class="mb-4"><h5 class="fw-bold mb-0 me-4"><span class="d-block mb-2">Client</span><span class="fs-12 fw-normal text-muted text-truncate-1-line">Quantities are stored in metric base units and shown in the display units chosen here.</span></h5></div>
                <?= view('shared/validation-errors.php', ['errors' => $errors, 'id' => 'settings-client-errors']) ?>
                <?= form_input($p, 'client_name', 'Client name', $settings['client_name'] ?? '', $errors, ['required' => true, 'maxlength' => 120, 'icon' => 'feather-briefcase', 'autofocus' => true]) ?>
                <?= form_input($p, 'subdomain', 'Subdomain', $settings['subdomain'] ?? '', $errors, ['readonly' => true, 'icon' => 'feather-globe', 'help' => 'Set when the account was provisioned.']) ?>
                <?= form_select($p, 'timezone', 'Time zone', $zones, $settings['timezone'] ?? '', $errors, ['required' => true]) ?>
                <?= form_select($p, 'volume_display_unit', 'Volume display unit', $volumeUnits, $settings['volume_display_unit'] ?? '', $errors, ['required' => true]) ?>
                <?= form_select($p, 'mass_display_unit', 'Mass display unit', $massUnits, $settings['mass_display_unit'] ?? '', $errors, ['required' => true]) ?>
                <?= form_select($p, 'fruit_display_unit', 'Fruit weight display unit', $massUnits, $settings['fruit_display_unit'] ?? '', $errors, ['required' => true]) ?>
                <?= form_checkbox($p, 'equipment_double_booking', 'Equipment may be double-booked', (bool) ($settings['equipment_double_booking'] ?? false), ['help' => 'Off: a booking that overlaps another on the same tank, press, line or equipment is refused. On: the person may tick "Book anyway" and the booking is marked shared on the schedule.']) ?>
            </div>
        </div>
        <div class="card" id="settings-client-company-card">
            <div class="card-body">
                <div class="mb-4"><h5 class="fw-bold mb-0 me-4"><span class="d-block mb-2">Company details</span><span class="fs-12 fw-normal text-muted">Printed at the top of the documents sent to others, such as a purchase order.</span></h5></div>
                <?= form_textarea($p, 'address', 'Address', $settings['address'] ?? '', $errors, ['rows' => 3, 'placeholder' => "Street\nCity, State ZIP", 'help' => 'One line of the address per line. Suppliers read this as where the company is and where to deliver.']) ?>
                <?= form_input($p, 'phone', 'Phone', $settings['phone'] ?? '', $errors, ['maxlength' => 40, 'icon' => 'feather-phone']) ?>
                <?= form_input($p, 'email', 'Email', $settings['email'] ?? '', $errors, ['type' => 'email', 'maxlength' => 200, 'icon' => 'feather-mail']) ?>
                <div class="row mb-0 align-items-center" id="settings-client-field-logo-row">
                    <div class="col-lg-4"><label class="fw-semibold" for="settings-client-field-logo" id="settings-client-field-logo-label">Logo:</label></div>
                    <div class="col-lg-8">
                        <?php if (!empty($settings['has_logo'])): ?>
                        <div class="mb-2"><img src="/settings/client/logo?v=<?= e(time()) ?>" alt="Company logo" id="settings-client-logo-preview" style="max-height: 70px; max-width: 260px" class="border rounded p-1 bg-white" /></div>
                        <?php endif; ?>
                        <input type="file" class="form-control<?= isset($errors['logo']) ? ' is-invalid' : '' ?>" id="settings-client-field-logo" name="logo" accept="image/png,image/jpeg" />
                        <?= isset($errors['logo']) ? '<div class="invalid-feedback d-block">' . e($errors['logo']) . '</div>' : '' ?>
                        <div class="fs-11 text-muted mt-1">PNG or JPG, 1 MB or smaller. A wide logo on a white or transparent background prints best.</div>
                        <?php if (!empty($settings['has_logo'])): ?>
                        <div class="form-check mt-2"><input class="form-check-input" type="checkbox" value="1" name="remove_logo" id="settings-client-field-remove-logo" /><label class="form-check-label" for="settings-client-field-remove-logo">Remove the logo</label></div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div></div>
</form>
