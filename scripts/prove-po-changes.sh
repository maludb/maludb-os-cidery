#!/usr/bin/env bash
# Proves db/042 under php -S on a scratch database: an approved purchase order is changed in place — quantity, price,
# shipping, a line added, a line removed — its lines keep their ids, it stays approved, and every save that changes
# something is one revision in the change log; what a receipt holds in place; a draft is not logged.
# Reads DB_NAME and APP_INTERNAL_PORT from config/.env (a scratch checkout's — it refuses the live database).
set -u
cd "$(dirname "$0")/.."
PORT=$(grep -E '^APP_INTERNAL_PORT=' config/.env | cut -d= -f2); DB=$(grep -E '^DB_NAME=' config/.env | cut -d= -f2)
case "$DB" in *_dev|*_prove*) ;; *) echo "refusing to run against $DB: a proof writes — only a *_dev or *_prove* database" >&2; exit 2;; esac
if ss -ltn | grep -q ":$PORT "; then echo "port $PORT is in use" >&2; exit 2; fi
PGPW=$(grep -E '^DB_PASSWORD=' config/.env | cut -d= -f2-); PGU=$(grep -E '^DB_USER=' config/.env | cut -d= -f2-)
pass=0; fail=0
check(){ if eval "$2"; then pass=$((pass+1)); echo "ok   $1"; else fail=$((fail+1)); echo "FAIL $1"; fi; }
sql() { PGPASSWORD=$PGPW psql -h 127.0.0.1 -U "$PGU" -d "$DB" -At -c "$1"; }
T=$(mktemp -d)
HASH=$(php -r "echo password_hash('owner-dev-password', PASSWORD_BCRYPT, ['cost' => 10]);")
sql "INSERT INTO app.users (email, display_name, password_hash, role, roles, status, email_verified_at)
     VALUES ('c-both@cidery.test', 'Change Both', '$HASH', 'purchasing', ARRAY['purchasing','receiving'], 'active', now())
     ON CONFLICT ((lower(email))) DO UPDATE SET password_hash = EXCLUDED.password_hash, roles = EXCLUDED.roles, status='active'" >/dev/null
php -S 127.0.0.1:$PORT -t html html/_router.php >$T/php.log 2>&1 & PHP_PID=$!
trap 'kill $PHP_PID 2>/dev/null; rm -rf $T' EXIT
sleep 1.5; U="http://127.0.0.1:$PORT"; P=$T/jar
t=$(curl -s -b $P -c $P $U/login | grep -o 'name="csrf_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
curl -s -o /dev/null -b $P -c $P -X POST --data-urlencode "csrf_token=$t" --data-urlencode "email=c-both@cidery.test" --data-urlencode "password=owner-dev-password" $U/login
CSRF=$(curl -s -b $P "$U/settings/profile" | grep -o 'name="csrf_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
post() { curl -s -o $T/out.html -D $T/hdr -w '%{http_code}' -b $P -H 'HX-Request: true' -X POST --data-urlencode "csrf_token=$CSRF" "$@"; }
# A line: n, stored id (or ''), item, quantity, price — by the mL, items 36 and 38 as on the copy of the live data this was written against.
line() { echo ${2:+--data-urlencode "lines[$1][id]=$2"} --data-urlencode "lines[$1][item_id]=$3" --data-urlencode "lines[$1][qty_ordered]=$4" --data-urlencode "lines[$1][purchase_unit_code]=mL" --data-urlencode "lines[$1][unit_price]=$5"; }
SUP=$(sql "select supplier_id from app.purchase_orders order by id desc limit 1")
HEAD=(--data-urlencode "supplier_id=$SUP" --data-urlencode "premises_id=1" --data-urlencode "ordered_on=2026-12-20")

code=$(post "${HEAD[@]}" $(line n1 '' 36 1000 0.5) $(line n2 '' 38 1000 0.5) "$U/purchase-orders/save"); D=$(sql "select max(id) from app.purchase_orders")
code=$(post --data-urlencode "id=$D" "${HEAD[@]}" $(line n1 '' 36 900 0.5) $(line n2 '' 38 1000 0.5) --data-urlencode "approve=1" "$U/purchase-orders/save"); PO=$D
check "a draft changed and then approved is revision 0 with no change log ($code)" "[ $code = 200 ] && [ \"\$(sql \"select status || '|' || revision || '|' || (select count(*) from app.purchase_order_changes where purchase_order_id=$PO) from app.purchase_orders where id=$PO\")\" = 'open|0|0' ]"
L1=$(sql "select id from app.purchase_order_lines where purchase_order_id=$PO and line_no=1"); L2=$(sql "select id from app.purchase_order_lines where purchase_order_id=$PO and line_no=2")
APPROVED=$(sql "select approved_by || '|' || approved_at from app.purchase_orders where id=$PO")
curl -s -b $P "$U/purchase-orders/$PO" > $T/view.html
check "the approved order offers Change, and a Changes tab with nothing in it" "grep -q 'id=\"purchase-order-view-edit-btn\"' $T/view.html && grep -q '<span>Change</span>' $T/view.html && grep -q 'Changes (0)' $T/view.html && grep -q 'No changes since this order was approved' $T/view.html"
curl -s -b $P "$U/purchase-orders/$PO/edit" > $T/form.html
check "its form saves changes only, asks for a reason, fixes the supplier and carries the line ids" "grep -q 'id=\"purchase-order-form-save-changes-btn\"' $T/form.html && ! grep -q 'purchase-order-form-approve-btn' $T/form.html && grep -q 'name=\"reason\"' $T/form.html && grep -q 'name=\"lines\[n1\]\[id\]\"[^>]*value=\"$L1\"' $T/form.html && ! grep -q 'purchase-order-form-new-supplier-btn' $T/form.html"

code=$(post --data-urlencode "id=$PO" "${HEAD[@]}" --data-urlencode "shipping_cost=80" --data-urlencode "reason=Supplier revised the quote" $(line n1 $L1 36 1200 0.55) $(line n2 $L2 38 1000 0.5) $(line n3 '' 36 500 0.6) "$U/purchase-orders/save")
check "quantity, price and shipping changed and a line added: revision 1, still open ($code)" "[ $code = 200 ] && [ \"\$(sql \"select status || '|' || revision || '|' || shipping_cost from app.purchase_orders where id=$PO\")\" = 'open|1|80.00' ]"
check "the lines keep their ids; the new one is line 3" "[ \"\$(sql \"select string_agg(line_no || ':' || id || ':' || qty_ordered::float || ':' || unit_price::float || ':' || status, ',' order by line_no) from app.purchase_order_lines where purchase_order_id=$PO\")\" = \"1:$L1:1200:0.55:open,2:$L2:1000:0.5:open,3:\$(sql \"select id from app.purchase_order_lines where purchase_order_id=$PO and line_no=3\"):500:0.6:open\" ]"
check "the approval is untouched" "[ \"\$(sql \"select approved_by || '|' || approved_at from app.purchase_orders where id=$PO\")\" = \"$APPROVED\" ]"
check "the change log has one row: who, why, and the four changes" "[ \"\$(sql \"select c.revision || '|' || u.display_name || '|' || c.reason || '|' || jsonb_array_length(c.changes) from app.purchase_order_changes c join app.users u on u.id = c.changed_by where c.purchase_order_id=$PO\")\" = '1|Change Both|Supplier revised the quote|4' ]"
C36=$(sql "select code from app.items where id=36"); C38=$(sql "select code from app.items where id=38")
GOT=$(sql "select string_agg((x->>'what') || ': ' || (x->>'from') || ' -> ' || (x->>'to'), '; ' order by o) from app.purchase_order_changes c, jsonb_array_elements(c.changes) with ordinality as e(x, o) where c.purchase_order_id=$PO")
WANT="Shipping cost: \$0.00 -> \$80.00; Line 1 ($C36) quantity: 900 mL -> 1,200 mL; Line 1 ($C36) price: \$0.50 -> \$0.55; Line 3 added:  -> $C36, 500 mL at \$0.60"
check "each change says what, from and to" '[ "$GOT" = "$WANT" ]'
check "the activity log has it too" "[ \$(sql \"select count(*) from app.activity_log where entity_type='purchase_order' and entity_id=$PO and action='po_changed'\") = 1 ]"
curl -s -b $P "$U/purchase-orders/$PO" > $T/view.html
check "the order page shows Revision 1 and the change with its reason" "grep -q 'id=\"purchase-order-view-revision\">Revision 1' $T/view.html && grep -q 'Changes (1)' $T/view.html && grep -q 'Supplier revised the quote' $T/view.html && grep -q '1,200 mL' $T/view.html"
L3=$(sql "select id from app.purchase_order_lines where purchase_order_id=$PO and line_no=3")
code=$(post --data-urlencode "id=$PO" "${HEAD[@]}" --data-urlencode "shipping_cost=80" $(line n1 $L1 36 1200 0.55) $(line n2 $L2 38 1000 0.5) $(line n3 $L3 36 500 0.6) "$U/purchase-orders/save")
check "saving with nothing changed writes no revision ($code)" "[ $code = 200 ] && [ \"\$(sql \"select revision || '|' || (select count(*) from app.purchase_order_changes where purchase_order_id=$PO) from app.purchase_orders where id=$PO\")\" = '1|1' ]"

# Receive 250 mL of line 1: the line is now held in place.
LOC=$(sql "select id from app.locations where premises_id=1 and active order by (kind='receiving') desc, id limit 1")
code=$(post --data-urlencode "purchase_order_id=$PO" --data-urlencode "premises_id=1" --data-urlencode "receiving_location_id=$LOC" --data-urlencode "received_at=2026-12-21T10:00" --data-urlencode "receive=1" \
  --data-urlencode "lines[n1][item_id]=36" --data-urlencode "lines[n1][purchase_order_line_id]=$L1" --data-urlencode "lines[n1][qty_received]=250" --data-urlencode "lines[n1][purchase_unit_code]=mL" --data-urlencode "lines[n1][unit_price]=0.55" "$U/receipts/save")
check "250 mL of line 1 is received; the order is partial ($code)" "[ $code = 200 ] && [ \$(sql \"select status from app.purchase_orders where id=$PO\") = partial ]"
curl -s -b $P "$U/purchase-orders/$PO/edit" > $T/form.html
check "the received line's item is fixed and it has no Remove button; the others still do" "grep -q 'id=\"purchase-order-form-line-n1-item-locked\"' $T/form.html && ! grep -q 'id=\"purchase-order-form-line-n1-remove-btn\"' $T/form.html && grep -q 'id=\"purchase-order-form-line-n2-remove-btn\"' $T/form.html"
code=$(post --data-urlencode "id=$PO" "${HEAD[@]}" --data-urlencode "shipping_cost=80" $(line n1 $L1 36 100 0.55) $(line n2 $L2 38 1000 0.5) $(line n3 $L3 36 500 0.6) "$U/purchase-orders/save")
check "ordering less than was received is refused ($code)" "[ $code = 422 ] && grep -q 'Already received' $T/out.html"
code=$(post --data-urlencode "id=$PO" "${HEAD[@]}" --data-urlencode "shipping_cost=80" $(line n2 $L2 38 1000 0.5) $(line n3 $L3 36 500 0.6) "$U/purchase-orders/save")
check "removing the received line is refused ($code)" "[ $code = 422 ] && grep -q 'is on a receipt and cannot be removed' $T/out.html"
code=$(post --data-urlencode "id=$PO" "${HEAD[@]}" --data-urlencode "shipping_cost=80" $(line n1 $L1 38 1200 0.55) $(line n2 $L2 38 1000 0.5) $(line n3 $L3 36 500 0.6) "$U/purchase-orders/save")
check "changing the received line's item is refused; nothing was logged by the refusals ($code)" "[ $code = 422 ] && grep -q 'its item cannot change' $T/out.html && [ \$(sql \"select revision from app.purchase_orders where id=$PO\") = 1 ]"
code=$(post --data-urlencode "id=$PO" "${HEAD[@]}" --data-urlencode "shipping_cost=80" $(line n1 $L1 36 1500 0.55) $(line n3 $L3 36 500 0.6) "$U/purchase-orders/save")
check "raising the received line and removing an unreceived one: revision 2, still partial ($code)" "[ $code = 200 ] && [ \"\$(sql \"select status || '|' || revision from app.purchase_orders where id=$PO\")\" = 'partial|2' ] && [ \"\$(sql \"select string_agg(line_no || ':' || status, ',' order by line_no) from app.purchase_order_lines where purchase_order_id=$PO\")\" = '1:partial,3:open' ]"
GOT=$(sql "select string_agg((x->>'what') || ': ' || (x->>'from'), '; ' order by o) from app.purchase_order_changes c, jsonb_array_elements(c.changes) with ordinality as e(x, o) where c.purchase_order_id=$PO and c.revision=2 and x->>'what' like '%removed'")
WANT="Line 2 removed: $C38, 1,000 mL at \$0.50"
check "the log says the line was removed, with what it was" '[ "$GOT" = "$WANT" ]'
code=$(post --data-urlencode "id=$PO" "${HEAD[@]}" --data-urlencode "shipping_cost=80" $(line n1 $L1 36 250 0.55) "$U/purchase-orders/save")
check "cut down to what was received, the order closes: revision 3 ($code)" "[ $code = 200 ] && [ \"\$(sql \"select status || '|' || revision from app.purchase_orders where id=$PO\")\" = 'closed|3' ]"
code=$(post --data-urlencode "id=$PO" "${HEAD[@]}" $(line n1 $L1 36 300 0.55) "$U/purchase-orders/save")
check "a closed order can no longer be changed ($code)" "[ $code = 422 ] && grep -q 'can no longer be changed' $T/out.html && [ \$(sql \"select revision from app.purchase_orders where id=$PO\") = 3 ]"
check "the change log cannot be rewritten" "! sql \"update app.purchase_order_changes set reason = 'x' where purchase_order_id=$PO\" 2>/dev/null | grep -q UPDATE && [ \"\$(sql \"select count(*) from app.purchase_order_changes where purchase_order_id=$PO and reason = 'x'\")\" = 0 ]"
check "no PHP errors were logged" "! grep -qiE 'warning|fatal|notice|deprecated' $T/php.log"
[ $fail = 0 ] || grep -iE 'warning|fatal|notice' $T/php.log | head -5
echo "passed $pass, failed $fail"
