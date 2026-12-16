#!/usr/bin/env bash
# Proves Save and Approve on the purchase order form under php -S on a scratch database: the two buttons, a draft
# still a draft, an order saved open and approved by the person saving, both events logged, the order offered when
# receiving, a draft approved from its edit form, the refusals (no lines; a role without purchasing.write).
# Reads DB_NAME and APP_INTERNAL_PORT from config/.env (a scratch checkout's — it refuses the live database).
set -u
cd "$(dirname "$0")/.."
PORT=$(grep -E '^APP_INTERNAL_PORT=' config/.env | cut -d= -f2); DB=$(grep -E '^DB_NAME=' config/.env | cut -d= -f2)
case "$DB" in *_dev|*_prove*) ;; *) echo "refusing to run against $DB: a proof writes — only a *_dev or *_prove* database" >&2; exit 2;; esac
PGPW=$(grep -E '^DB_PASSWORD=' config/.env | cut -d= -f2-); PGU=$(grep -E '^DB_USER=' config/.env | cut -d= -f2-)
pass=0; fail=0
check(){ if eval "$2"; then pass=$((pass+1)); echo "ok   $1"; else fail=$((fail+1)); echo "FAIL $1"; fi; }
sql() { PGPASSWORD=$PGPW psql -h 127.0.0.1 -U "$PGU" -d "$DB" -At -c "$1"; }
T=$(mktemp -d)
HASH=$(php -r "echo password_hash('owner-dev-password', PASSWORD_BCRYPT, ['cost' => 10]);")
sql "INSERT INTO app.users (email, display_name, password_hash, role, roles, status, email_verified_at)
     SELECT 'p-' || k || '@cidery.test', 'PO ' || k, '$HASH', k, ARRAY[k], 'active', now() FROM unnest(ARRAY['purchasing','receiving']) k
     ON CONFLICT ((lower(email))) DO UPDATE SET password_hash = EXCLUDED.password_hash, roles = EXCLUDED.roles, status='active'" >/dev/null
php -S 127.0.0.1:$PORT -t html html/_router.php >$T/php.log 2>&1 & PHP_PID=$!
trap 'kill $PHP_PID 2>/dev/null; rm -rf $T' EXIT
sleep 1.5; U="http://127.0.0.1:$PORT"
login() { local jar=$T/jar-$1; local t; t=$(curl -s -b $jar -c $jar $U/login | grep -o 'name="csrf_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
  curl -s -o /dev/null -b $jar -c $jar -X POST --data-urlencode "csrf_token=$t" --data-urlencode "email=p-$1@cidery.test" --data-urlencode "password=owner-dev-password" $U/login; }
login purchasing; login receiving
P=$T/jar-purchasing
CSRF=$(curl -s -b $P "$U/settings/profile" | grep -o 'name="csrf_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
post() { curl -s -o $T/out.html -D $T/hdr -w '%{http_code}' -b $P -H 'HX-Request: true' -X POST --data-urlencode "csrf_token=$CSRF" "$@"; }
SUP=$(sql "select supplier_id from app.purchase_orders order by id desc limit 1")
curl -s -b $P "$U/purchase-orders/new" > $T/form.html
check "the form offers Save as Draft and Save and Approve" "grep -q 'Save as Draft' $T/form.html && grep -q 'id=\"purchase-order-form-approve-btn\"' $T/form.html && grep -q 'name=\"approve\" value=\"1\"' $T/form.html"
# The line is item 36 by the mL, as on the copy of the live data this was written against.
L=(--data-urlencode "supplier_id=$SUP" --data-urlencode "premises_id=1" --data-urlencode "lines[n1][item_id]=36" --data-urlencode "lines[n1][qty_ordered]=1000" --data-urlencode "lines[n1][purchase_unit_code]=mL" --data-urlencode "lines[n1][unit_price]=0.5")
N0=$(sql "select count(*) from app.purchase_orders")
code=$(post "${L[@]}" "$U/purchase-orders/save"); D=$(sql "select max(id) from app.purchase_orders")
check "Save as Draft still makes a draft ($code)" "[ $code = 200 ] && [ \$(sql \"select status from app.purchase_orders where id=$D\") = draft ] && [ \$(sql \"select count(*) from app.purchase_orders\") = $((N0+1)) ]"
code=$(post "${L[@]}" --data-urlencode "approve=1" "$U/purchase-orders/save"); A=$(sql "select max(id) from app.purchase_orders")
check "Save and Approve makes an open order, approved by the person saving ($code)" "[ $code = 200 ] && [ $A != $D ] && [ \"\$(sql \"select status || '|' || (approved_by = created_by) || '|' || (approved_at is not null) || '|' || (ordered_on is not null) from app.purchase_orders where id=$A\")\" = 'open|true|true|true' ]"
check "both events are logged, in order" "[ \"\$(sql \"select string_agg(action, ',' order by id) from app.activity_log where entity_type='purchase_order' and entity_id=$A and action like 'po_%'\")\" = 'po_created,po_approved' ]"
check "it sends the person to the order" "grep -i '^hx-location' $T/hdr | tr -d '\\\\' | grep -q \"/purchase-orders/$A\""
curl -s -b $P "$U/purchase-orders/$A" > $T/view.html
check "the order page says approved and open for receiving" "grep -q 'approved and open for receiving' $T/view.html"
curl -s -b $T/jar-receiving "$U/receipts/new" > $T/rc.html
check "the new order is offered when receiving" "grep -q \"\$(sql \"select number from app.purchase_orders where id=$A\")\" $T/rc.html"
code=$(post --data-urlencode "id=$D" "${L[@]}" --data-urlencode "approve=1" "$U/purchase-orders/save")
check "editing a draft with Save and Approve approves it ($code)" "[ $code = 200 ] && [ \$(sql \"select status from app.purchase_orders where id=$D\") = open ]"
code=$(post --data-urlencode "supplier_id=$SUP" --data-urlencode "premises_id=1" --data-urlencode "approve=1" "$U/purchase-orders/save")
check "no lines: refused, nothing saved or approved ($code)" "[ $code = 422 ] && [ \$(sql \"select count(*) from app.purchase_orders\") = $((N0+2)) ] && grep -q 'Add at least one line' $T/out.html"
P=$T/jar-receiving; CSRF=$(curl -s -b $P "$U/settings/profile" | grep -o 'name="csrf_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
code=$(post "${L[@]}" --data-urlencode "approve=1" "$U/purchase-orders/save")
check "receiving alone cannot save or approve an order ($code)" "[ $code = 403 ] && [ \$(sql \"select count(*) from app.purchase_orders\") = $((N0+2)) ]"
echo "passed $pass, failed $fail"
