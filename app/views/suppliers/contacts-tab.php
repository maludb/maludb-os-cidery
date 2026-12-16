<?php /** @var array $supplier  @var array $contacts  @var array $contactInput  @var array $contactErrors  @var bool $canEdit
 * The supplier's contacts (db/027): a table of the people there, and — for purchasing — one form that adds a contact
 * or, when $contactInput carries an id, changes that one. Rendered inside #supplier-view-pane-contacts; the three
 * handlers (contacts-save, contacts-edit, contacts-delete) answer with this same fragment. */
$id = (int) $supplier['id'];
$p = 'supplier-contacts-form';
$paneTarget = '#supplier-view-pane-contacts';
$editingId = (int) ($contactInput['id'] ?? 0);
$base = '/suppliers/' . $id . '/contacts/';
?>
<div class="mb-4"><h5 class="fw-bold mb-0 me-4"><span class="d-block mb-2">Contacts</span><span class="fs-12 fw-normal text-muted text-truncate-1-line">The people you deal with at this supplier.</span></h5></div>
<?= view('shared/validation-errors.php', ['errors' => $contactErrors, 'id' => 'supplier-contacts-form-errors']) ?>
<div class="table-responsive mb-4">
    <table class="table table-hover mb-0" id="supplier-view-contacts-table">
        <thead class="thead-light">
            <tr>
                <th id="supplier-view-contacts-col-name">Name</th>
                <th id="supplier-view-contacts-col-office-phone">Office phone</th>
                <th id="supplier-view-contacts-col-mobile-phone">Mobile phone</th>
                <th id="supplier-view-contacts-col-email">Email</th>
                <th id="supplier-view-contacts-col-address">Address</th>
                <th id="supplier-view-contacts-col-notes">Notes</th>
                <th id="supplier-view-contacts-col-actions" class="text-end">Actions</th>
            </tr>
        </thead>
        <tbody id="supplier-view-contacts-tbody">
            <?php if ($contacts === []): ?>
            <tr id="supplier-view-contacts-empty"><td colspan="7" class="text-center text-muted py-4">This supplier has no contacts yet.</td></tr>
            <?php endif; ?>
            <?php foreach ($contacts as $row): $cid = (int) $row['id']; $r = 'supplier-contact-row-' . $cid; ?>
            <tr id="<?= e($r) ?>"<?= $cid === $editingId ? ' class="table-active"' : '' ?>>
                <td id="<?= e($r) ?>-name" class="fw-semibold"><?= e($row['name']) ?></td>
                <td id="<?= e($r) ?>-office-phone"><?php if ($row['office_phone'] !== null): ?><a href="tel:<?= e(preg_replace('/[^0-9+]/', '', $row['office_phone'])) ?>"><?= e($row['office_phone']) ?></a><?php endif; ?></td>
                <td id="<?= e($r) ?>-mobile-phone"><?php if ($row['mobile_phone'] !== null): ?><a href="tel:<?= e(preg_replace('/[^0-9+]/', '', $row['mobile_phone'])) ?>"><?= e($row['mobile_phone']) ?></a><?php endif; ?></td>
                <td id="<?= e($r) ?>-email"><?php if ($row['email'] !== null): ?><a href="mailto:<?= e($row['email']) ?>"><?= e($row['email']) ?></a><?php endif; ?></td>
                <td id="<?= e($r) ?>-address"><?= nl2br(e($row['address'])) ?></td>
                <td id="<?= e($r) ?>-notes" class="text-muted"><?= nl2br(e($row['notes'])) ?></td>
                <td id="<?= e($r) ?>-actions" class="text-end">
                    <?php if ($canEdit): ?>
                    <div class="hstack gap-2 justify-content-end">
                        <button type="button" id="<?= e($r) ?>-edit-btn" class="avatar-text avatar-md border-0 bg-transparent" data-bs-toggle="tooltip" title="Edit"
                            hx-get="<?= e($base) ?>edit" hx-vals='<?= e(json_encode(['contact_id' => $cid])) ?>' hx-target="<?= e($paneTarget) ?>" hx-swap="innerHTML" hx-push-url="false"><i class="feather-edit"></i></button>
                        <button type="button" id="<?= e($r) ?>-delete-btn" class="avatar-text avatar-md border-0 bg-transparent" data-bs-toggle="tooltip" title="Remove"
                            hx-post="<?= e($base) ?>delete" hx-vals='<?= e(json_encode(['contact_id' => $cid])) ?>' hx-target="<?= e($paneTarget) ?>" hx-swap="innerHTML"
                            hx-confirm="Remove <?= e($row['name']) ?> from this supplier's contacts?"><i class="feather-trash-2"></i></button>
                    </div>
                    <?php endif; ?>
                </td>
            </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php if ($canEdit): ?>
<form id="supplier-contacts-form" method="post" action="<?= e($base) ?>save" hx-post="<?= e($base) ?>save" hx-target="<?= e($paneTarget) ?>" hx-swap="innerHTML">
    <?= csrf_field() ?>
    <?php if ($editingId > 0): ?><input type="hidden" name="contact_id" id="supplier-contacts-form-field-contact-id" value="<?= e($editingId) ?>" /><?php endif; ?>
    <h6 class="fw-bold mb-4" id="supplier-contacts-form-title"><?= $editingId > 0 ? 'Change a contact' : 'Add a contact' ?></h6>
    <?= form_input($p, 'name', 'Name', $contactInput['name'] ?? '', $contactErrors, ['required' => true, 'maxlength' => 120, 'icon' => 'feather-user']) ?>
    <?= form_input($p, 'office_phone', 'Office phone', $contactInput['office_phone'] ?? '', $contactErrors, ['type' => 'tel', 'maxlength' => 40, 'icon' => 'feather-phone']) ?>
    <?= form_input($p, 'mobile_phone', 'Mobile phone', $contactInput['mobile_phone'] ?? '', $contactErrors, ['type' => 'tel', 'maxlength' => 40, 'icon' => 'feather-smartphone']) ?>
    <?= form_input($p, 'email', 'Email', $contactInput['email'] ?? '', $contactErrors, ['type' => 'email', 'maxlength' => 200, 'icon' => 'feather-mail']) ?>
    <?= form_textarea($p, 'address', 'Address', $contactInput['address'] ?? '', $contactErrors, ['rows' => 3]) ?>
    <?= form_textarea($p, 'notes', 'Notes', $contactInput['notes'] ?? '', $contactErrors, ['rows' => 3, 'last' => true]) ?>
    <div class="text-end mt-4 hstack gap-2 justify-content-end">
        <?php if ($editingId > 0): ?>
        <button type="button" id="supplier-contacts-form-cancel-btn" class="btn btn-light-brand" hx-get="<?= e($base) ?>edit" hx-target="<?= e($paneTarget) ?>" hx-swap="innerHTML" hx-push-url="false">Cancel</button>
        <?php endif; ?>
        <button type="submit" id="supplier-contacts-form-save-btn" class="btn btn-primary"><i class="<?= $editingId > 0 ? 'feather-check' : 'feather-plus' ?> me-2"></i><span><?= $editingId > 0 ? 'Save contact' : 'Add contact' ?></span></button>
    </div>
</form>
<?php endif; ?>
