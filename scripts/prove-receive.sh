#!/usr/bin/env bash
# Proves Save and Receive on the receipt form under php -S on a scratch database: the two buttons, a draft still a
# draft, a receipt saved posted in one step (lots, stock, the order's lines), what is logged, a draft received from
# its edit form, the refusals (no quantity; a role without receiving.write) leaving nothing behind.
# Reads DB_NAME and APP_INTERNAL_PORT from config/.env (a scratch checkout's — it refuses the live database).
# The lines are items 36 and 38 by the mL on open order 4, as on the copy of the live data this was written against.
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
     SELECT 'r-' || k || '@cidery.test', 'RC ' || k, '$HASH', k, ARRAY[k], 'active', now() FROM unnest(ARRAY['purchasing','receiving']) k
     ON CONFLICT ((lower(email))) DO UPDATE SET password_hash = EXCLUDED.password_hash, roles = EXCLUDED.roles, status='active'" >/dev/null
php -S 127.0.0.1:$PORT -t html html/_router.php >$T/php.log 2>&1 & PHP_PID=$!
trap 'kill $PHP_PID 2>/dev/null; rm -rf $T' EXIT
sleep 1.5; U="http://127.0.0.1:$PORT"
login() { local jar=$T/jar-$1; local t; t=$(curl -s -b $jar -c $jar $U/login | grep -o 'name="csrf_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
  curl -s -o /dev/null -b $jar -c $jar -X POST --data-urlencode "csrf_token=$t" --data-urlencode "email=r-$1@cidery.test" --data-urlencode "password=owner-dev-password" $U/login; }
login purchasing; login receiving
P=$T/jar-receiving
CSRF=$(curl -s -b $P "$U/settings/profile" | grep -o 'name="csrf_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
post() { curl -s -o $T/out.html -D $T/hdr -w '%{http_code}' -b $P -H 'HX-Request: true' -X POST --data-urlencode "csrf_token=$CSRF" "$@"; }
# An open order of its own, made by purchasing with Save and Approve.
PP=$T/jar-purchasing; PC=$(curl -s -b $PP "$U/settings/profile" | grep -o 'name="csrf_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
SUP=$(sql "select supplier_id from app.purchase_orders order by id desc limit 1")
curl -s -o /dev/null -b $PP -H 'HX-Request: true' -X POST --data-urlencode "csrf_token=$PC" --data-urlencode "supplier_id=$SUP" --data-urlencode "premises_id=1" --data-urlencode "approve=1" \
  --data-urlencode "lines[n1][item_id]=36" --data-urlencode "lines[n1][qty_ordered]=1000" --data-urlencode "lines[n1][purchase_unit_code]=mL" --data-urlencode "lines[n1][unit_price]=0.5" \
  --data-urlencode "lines[n2][item_id]=38" --data-urlencode "lines[n2][qty_ordered]=1000" --data-urlencode "lines[n2][purchase_unit_code]=mL" --data-urlencode "lines[n2][unit_price]=0.5" "$U/purchase-orders/save"
PO=$(sql "select max(id) from app.purchase_orders where status='open'"); L1=$(sql "select id from app.purchase_order_lines where purchase_order_id=$PO and item_id=36"); L2=$(sql "select id from app.purchase_order_lines where purchase_order_id=$PO and item_id=38")
LOC=$(sql "select id from app.locations where premises_id=1 and active order by (kind='receiving') desc, id limit 1")
H=(--data-urlencode "purchase_order_id=$PO" --data-urlencode "premises_id=1" --data-urlencode "receiving_location_id=$LOC" --data-urlencode "received_at=2026-12-16T15:00")
line() { echo --data-urlencode "lines[$1][item_id]=$2" --data-urlencode "lines[$1][purchase_order_line_id]=$3" --data-urlencode "lines[$1][qty_received]=$4" --data-urlencode "lines[$1][purchase_unit_code]=mL" --data-urlencode "lines[$1][unit_price]=0.5"; }
counts() { sql "select (select count(*) from app.goods_receipts) || '-' || (select count(*) from app.lots)"; }

curl -s -b $P "$U/receipts/new" > $T/form.html
check "the form offers Save and Receive beside Save as Draft" "grep -q 'id=\"receipt-form-receive-btn\"' $T/form.html && grep -q 'name=\"receive\" value=\"1\"' $T/form.html && grep -q 'Save as Draft' $T/form.html"
C0=$(counts)
code=$(post "${H[@]}" $(line n1 36 $L1 400) "$U/receipts/save"); D=$(sql "select max(id) from app.goods_receipts")
check "Save as Draft still makes a draft and no lot ($code)" "[ $code = 200 ] && [ \$(sql \"select status from app.goods_receipts where id=$D\") = draft ] && [ \$(counts | cut -d- -f2) = \$(echo $C0 | cut -d- -f2) ]"
LOTS0=$(sql "select count(*) from app.lots")
code=$(post "${H[@]}" $(line n1 36 $L1 250) $(line n2 38 $L2 1000) --data-urlencode "receive=1" "$U/receipts/save"); R=$(sql "select max(id) from app.goods_receipts")
check "Save and Receive posts the receipt in one step ($code)" "[ $code = 200 ] && [ $R != $D ] && [ \$(sql \"select status from app.goods_receipts where id=$R\") = posted ]"
check "two lots are created from it" "[ \$(sql \"select count(*) from app.lots\") = $((LOTS0+2)) ] && [ \$(sql \"select count(*) from app.lots l join app.goods_receipt_lines rl on l.source_kind='receipt_line' and l.source_id=rl.id where rl.goods_receipt_id=$R\") = 2 ]"
check "the stock is on hand at the receiving location" "[ \$(sql \"select count(*) from app.inventory_balances b join app.lots l on l.id=b.lot_id join app.goods_receipt_lines rl on l.source_kind='receipt_line' and l.source_id=rl.id where rl.goods_receipt_id=$R and b.qty_on_hand > 0 and b.location_id=$LOC\") = 2 ]"
check "the order's lines move: one partly received, one fully; the order partial" "[ \"\$(sql \"select string_agg(status, ',' order by id) from app.purchase_order_lines where purchase_order_id=$PO\")\" = 'partial,received' ] && [ \$(sql \"select status from app.purchase_orders where id=$PO\") = partial ]"
check "created and posted are both logged, in order" "[ \"\$(sql \"select string_agg(action, ',' order by id) from app.activity_log where entity_type='goods_receipt' and entity_id=$R and action in ('receipt_created','receipt_posted')\")\" = 'receipt_created,receipt_posted' ]"
check "it sends the person to the receipt" "grep -i '^hx-location' $T/hdr | sed 's/[\\\\]//g' | grep -q /receipts/$R"
curl -s -b $P "$U/receipts/$R" > $T/view.html
check "the receipt page says received, with the lots" "grep -q 'received: 2 lot(s) created' $T/view.html"
code=$(post --data-urlencode "id=$D" "${H[@]}" $(line n1 36 $L1 400) --data-urlencode "receive=1" "$U/receipts/save")
check "a draft is received from its edit form ($code)" "[ $code = 200 ] && [ \$(sql \"select status from app.goods_receipts where id=$D\") = posted ]"
C1=$(counts)
code=$(post "${H[@]}" --data-urlencode "receive=1" "$U/receipts/save")
check "no lines: refused, nothing saved ($code)" "[ $code = 422 ] && [ \$(counts) = $C1 ]"
code=$(post --data-urlencode "id=$D" "${H[@]}" $(line n1 36 $L1 5) --data-urlencode "receive=1" "$U/receipts/save")
check "a posted receipt cannot be saved or received again ($code)" "[ $code = 422 ] && [ \$(counts) = $C1 ]"
P=$T/jar-purchasing; CSRF=$(curl -s -b $P "$U/settings/profile" | grep -o 'name="csrf_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
code=$(post "${H[@]}" $(line n1 36 $L1 5) --data-urlencode "receive=1" "$U/receipts/save")
check "purchasing alone cannot receive ($code)" "[ $code = 403 ] && [ \$(counts) = $C1 ]"
echo "passed $pass, failed $fail"
