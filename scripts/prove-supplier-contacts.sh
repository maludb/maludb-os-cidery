#!/usr/bin/env bash
# Proves supplier contacts (db/027; docs/21-supplier-contacts.md) under php -S on a scratch database:
# the migration's first rows, the Contacts tab on the supplier screen, add / validation / edit / change / remove as
# purchasing, the refusals (a role without purchasing.write, a contact of another supplier), what is logged.
# Reads DB_NAME and APP_INTERNAL_PORT from config/.env (a scratch checkout's — it refuses the live database).
set -u
cd "$(dirname "$0")/.."
PORT=$(grep -E '^APP_INTERNAL_PORT=' config/.env | cut -d= -f2); DB=$(grep -E '^DB_NAME=' config/.env | cut -d= -f2)
case "$DB" in *_dev|*_prove*) ;; *) echo "refusing to run against $DB: a proof writes — only a *_dev or *_prove* database" >&2; exit 2;; esac
PGPW=$(grep -E '^DB_PASSWORD=' config/.env | cut -d= -f2-); PGU=$(grep -E '^DB_USER=' config/.env | cut -d= -f2-)
pass=0; fail=0
ok()  { pass=$((pass+1)); echo "ok   $1"; }
bad() { fail=$((fail+1)); echo "FAIL $1"; }
check(){ if eval "$2"; then ok "$1"; else bad "$1"; fi; }
sql() { PGPASSWORD=$PGPW psql -h 127.0.0.1 -U "$PGU" -d "$DB" -At -c "$1"; }
T=$(mktemp -d)
HASH=$(php -r "echo password_hash('owner-dev-password', PASSWORD_BCRYPT, ['cost' => 10]);")
sql "INSERT INTO app.users (email, display_name, password_hash, role, roles, status, email_verified_at)
     SELECT 'c-' || k || '@cidery.test', 'Contacts ' || k, '$HASH', k, ARRAY[k], 'active', now() FROM unnest(ARRAY['purchasing','receiving','viewer']) k
     ON CONFLICT ((lower(email))) DO UPDATE SET password_hash = EXCLUDED.password_hash, role = EXCLUDED.role, roles = EXCLUDED.roles, status = 'active'" >/dev/null
sql "DELETE FROM app.supplier_contacts WHERE supplier_id IN (SELECT id FROM app.suppliers WHERE name LIKE 'Contacts Proof %'); DELETE FROM app.suppliers WHERE name LIKE 'Contacts Proof %';
     INSERT INTO app.suppliers (name, kind, contact_name, email, phone) VALUES ('Contacts Proof A', 'vendor', NULL, NULL, NULL), ('Contacts Proof B', 'vendor', 'Bea Other', 'bea@example.test', '555-0100');
     INSERT INTO app.supplier_contacts (supplier_id, name) SELECT id, 'Bea Other' FROM app.suppliers WHERE name = 'Contacts Proof B'" >/dev/null
A=$(sql "select id from app.suppliers where name='Contacts Proof A'"); B=$(sql "select id from app.suppliers where name='Contacts Proof B'"); BC=$(sql "select id from app.supplier_contacts where supplier_id=$B")
php -S 127.0.0.1:$PORT -t html html/_router.php >$T/php.log 2>&1 & PHP_PID=$!
trap 'kill $PHP_PID 2>/dev/null; rm -rf $T' EXIT
sleep 1.5; U="http://127.0.0.1:$PORT"
login() { local jar=$T/jar-$1; local t; t=$(curl -s -b $jar -c $jar $U/login | grep -o 'name="csrf_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
  curl -s -o /dev/null -b $jar -c $jar -X POST --data-urlencode "csrf_token=$t" --data-urlencode "email=c-$1@cidery.test" --data-urlencode "password=owner-dev-password" $U/login; }
for who in purchasing receiving viewer; do login $who; done
P=$T/jar-purchasing
CSRF=$(curl -s -b $P "$U/settings/profile" | grep -o 'name="csrf_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
post() { curl -s -o $T/out.html -w '%{http_code}' -b $P -H 'HX-Request: true' -X POST --data-urlencode "csrf_token=$CSRF" "$@"; }

echo "== the screen"
curl -s -b $P "$U/suppliers/$A" > $T/view.html
check "the supplier screen has a Contacts tab after Overview, once" "[ \$(grep -c 'id=\"supplier-view-tab-contacts\"' $T/view.html) = 1 ] && [ \$(grep -o 'id=\"supplier-view-tab-[a-z]*\"' $T/view.html | sed -n 2p) = 'id=\"supplier-view-tab-contacts\"' ]"
check "an empty supplier says so and offers the form with all six fields" "grep -q 'supplier-view-contacts-empty' $T/view.html && [ \$(grep -oE 'id=\"supplier-contacts-form-field-(name|office-phone|mobile-phone|email|address|notes)\"' $T/view.html | wc -l) = 6 ]"
curl -s -b $T/jar-viewer "$U/suppliers/$B" > $T/viewer.html
check "a viewer sees the contacts and no form or buttons" "grep -q 'Bea Other' $T/viewer.html && grep -q 'supplier-view-contacts-table' $T/viewer.html && ! grep -q 'supplier-contacts-form' $T/viewer.html && ! grep -q 'delete-btn\" class=\"avatar-text' $T/viewer.html"
check "the overview's single contact is still shown" "grep -q 'supplier-view-detail-contact-name' $T/viewer.html"

echo "== add"
code=$(post --data-urlencode "name=Dana Field" --data-urlencode "office_phone=555-0101" --data-urlencode "mobile_phone=+1 (555) 010-2" --data-urlencode "email=dana@example.test" --data-urlencode "address=1 Orchard Rd
Suite 2" --data-urlencode "notes=Calls back <fast>" "$U/suppliers/$A/contacts/save")
C1=$(sql "select id from app.supplier_contacts where supplier_id=$A and name='Dana Field'")
check "a contact is added with every field ($code)" "[ $code = 200 ] && [ \"\$(sql \"select office_phone || '|' || mobile_phone || '|' || email || '|' || replace(address, E'\\n', '/') || '|' || notes from app.supplier_contacts where id=$C1\")\" = '555-0101|+1 (555) 010-2|dana@example.test|1 Orchard Rd/Suite 2|Calls back <fast>' ]"
check "the answer is the tab alone: the row, links for phone and email, the note escaped, an empty form" "grep -q 'id=\"supplier-contact-row-$C1\"' $T/out.html && grep -q 'href=\"tel:+15550102\"' $T/out.html && grep -q 'href=\"mailto:dana@example.test\"' $T/out.html && grep -q 'Calls back &lt;fast&gt;' $T/out.html && ! grep -q '<html' $T/out.html && grep -q 'id=\"supplier-contacts-form-field-name\" name=\"name\" value=\"\"' $T/out.html"
post --data-urlencode "name=Eli Second" "$U/suppliers/$A/contacts/save" >/dev/null
check "a second contact with only a name; two rows, in name order" "[ \$(sql \"select count(*) from app.supplier_contacts where supplier_id=$A\") = 2 ] && [ \$(grep -o 'id=\"supplier-contact-row-[0-9]*\"' $T/out.html | head -1) = 'id=\"supplier-contact-row-$C1\"' ]"
code=$(post --data-urlencode "name=" --data-urlencode "email=not-an-email" --data-urlencode "notes=kept" "$U/suppliers/$A/contacts/save")
check "no name and a bad email are refused together, what was typed kept ($code)" "[ $code = 422 ] && grep -q 'Name is required' $T/out.html && grep -q 'Enter a valid email address' $T/out.html && grep -q '>kept</textarea>' $T/out.html && [ \$(sql \"select count(*) from app.supplier_contacts where supplier_id=$A\") = 2 ]"
code=$(post --data-urlencode "name=$(printf 'n%.0s' $(seq 1 121))" "$U/suppliers/$A/contacts/save")
check "a name over 120 characters is refused, not cut ($code)" "[ $code = 422 ] && grep -q 'Name is at most 120 characters' $T/out.html"

echo "== change"
curl -s -b $P -H 'HX-Request: true' "$U/suppliers/$A/contacts/edit?contact_id=$C1" > $T/edit.html
check "Edit fills the form for that contact and marks its row" "grep -q 'name=\"contact_id\" id=\"supplier-contacts-form-field-contact-id\" value=\"$C1\"' $T/edit.html && grep -q 'name=\"name\" value=\"Dana Field\"' $T/edit.html && grep -q 'Change a contact' $T/edit.html && grep -q 'id=\"supplier-contact-row-$C1\" class=\"table-active\"' $T/edit.html && grep -q 'supplier-contacts-form-cancel-btn' $T/edit.html"
code=$(post --data-urlencode "contact_id=$C1" --data-urlencode "name=Dana Field-Ross" --data-urlencode "mobile_phone=555-0199" "$U/suppliers/$A/contacts/save")
check "the contact is changed; a field left empty is cleared; no row added ($code)" "[ $code = 200 ] && [ \"\$(sql \"select name || '|' || mobile_phone || '|' || coalesce(office_phone,'-') || '|' || coalesce(email,'-') from app.supplier_contacts where id=$C1\")\" = 'Dana Field-Ross|555-0199|-|-' ] && [ \$(sql \"select count(*) from app.supplier_contacts where supplier_id=$A\") = 2 ] && grep -q 'Add a contact' $T/out.html"
code=$(post --data-urlencode "contact_id=$C1" --data-urlencode "name=" "$U/suppliers/$A/contacts/save")
check "a refused change stays a change (the id kept) ($code)" "[ $code = 422 ] && grep -q 'name=\"contact_id\" id=\"supplier-contacts-form-field-contact-id\" value=\"$C1\"' $T/out.html"

echo "== refusals"
check "another supplier's contact cannot be edited, changed or removed through this one (404 ×3)" "[ \$(curl -s -o /dev/null -w '%{http_code}' -b $P \"$U/suppliers/$A/contacts/edit?contact_id=$BC\") = 404 ] && [ \$(post --data-urlencode contact_id=$BC --data-urlencode name=X \"$U/suppliers/$A/contacts/save\") = 404 ] && [ \$(post --data-urlencode contact_id=$BC \"$U/suppliers/$A/contacts/delete\") = 404 ] && [ \"\$(sql \"select name from app.supplier_contacts where id=$BC\")\" = 'Bea Other' ]"
RJ=$T/jar-receiving; RC=$(curl -s -b $RJ "$U/settings/profile" | grep -o 'name="csrf_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
check "receiving (sees vendors, holds no purchasing.write) is refused add, edit and remove (403 ×3)" "[ \$(curl -s -o /dev/null -w '%{http_code}' -b $RJ -X POST --data-urlencode csrf_token=$RC --data-urlencode name=X \"$U/suppliers/$A/contacts/save\") = 403 ] && [ \$(curl -s -o /dev/null -w '%{http_code}' -b $RJ \"$U/suppliers/$A/contacts/edit?contact_id=$C1\") = 403 ] && [ \$(curl -s -o /dev/null -w '%{http_code}' -b $RJ -X POST --data-urlencode csrf_token=$RC --data-urlencode contact_id=$C1 \"$U/suppliers/$A/contacts/delete\") = 403 ] && curl -s -b $RJ \"$U/suppliers/$A\" | grep -q 'Dana Field-Ross'"
check "without the CSRF token a save is refused" "[ \$(curl -s -o /dev/null -w '%{http_code}' -b $P -X POST --data-urlencode name=X \"$U/suppliers/$A/contacts/save\") != 200 ] && [ \$(sql \"select count(*) from app.supplier_contacts where supplier_id=$A\") = 2 ]"

echo "== remove"
code=$(post --data-urlencode "contact_id=$C1" "$U/suppliers/$A/contacts/delete")
check "a contact is removed; the other stays ($code)" "[ $code = 200 ] && [ \"\$(sql \"select string_agg(name, ',') from app.supplier_contacts where supplier_id=$A\")\" = 'Eli Second' ] && ! grep -q 'supplier-contact-row-$C1' $T/out.html"
check "added, updated and removed are each logged against the supplier with before and after" "[ \"\$(sql \"select string_agg(action, ',' order by id) from app.activity_log where entity_type='supplier' and entity_id=$A and action like 'supplier_contact_%'\")\" = 'supplier_contact_added,supplier_contact_added,supplier_contact_updated,supplier_contact_removed' ] && sql \"select before::text || after::text from app.activity_log where entity_id=$A and action='supplier_contact_updated'\" | grep -q 'Dana Field\\\".*Dana Field-Ross'"
sql "DELETE FROM app.suppliers WHERE id = $A" >/dev/null
check "deleting a supplier takes its contacts with it" "[ \$(sql \"select count(*) from app.supplier_contacts where supplier_id=$A\") = 0 ]"
check "php logged no error" "! grep -qiE 'fatal|warning|uncaught|PDOException|deprecated' $T/php.log"
echo; echo "$pass passed, $fail failed"; [ $fail = 0 ]
