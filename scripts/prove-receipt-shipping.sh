#!/usr/bin/env bash
# Proves db/041 under php -S on a scratch database: a purchase order's shipping goes into the cost of the lots
# received — a part receipt takes its share by value, the receipt that completes the order takes the rest, each
# line's lot costs purchase price plus its share, and the receipt's journal and draft bill carry the same amounts.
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
     VALUES ('s-both@cidery.test', 'Ship both', '$HASH', 'purchasing', ARRAY['purchasing','receiving'], 'active', now())
     ON CONFLICT ((lower(email))) DO UPDATE SET password_hash = EXCLUDED.password_hash, roles = EXCLUDED.roles, status='active'" >/dev/null
php -S 127.0.0.1:$PORT -t html html/_router.php >$T/php.log 2>&1 & PHP_PID=$!
trap 'kill $PHP_PID 2>/dev/null; rm -rf $T' EXIT
sleep 1.5; U="http://127.0.0.1:$PORT"; P=$T/jar
t=$(curl -s -b $P -c $P $U/login | grep -o 'name="csrf_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
curl -s -o /dev/null -b $P -c $P -X POST --data-urlencode "csrf_token=$t" --data-urlencode "email=s-both@cidery.test" --data-urlencode "password=owner-dev-password" $U/login
CSRF=$(curl -s -b $P "$U/settings/profile" | grep -o 'name="csrf_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
post() { curl -s -o $T/out.html -D $T/hdr -w '%{http_code}' -b $P -H 'HX-Request: true' -X POST --data-urlencode "csrf_token=$CSRF" "$@"; }

# Items 36 and 38 by the mL at $0.50, as on the copy of the live data this was written against: an order worth $1,000 with $100 shipping.
SUP=$(sql "select supplier_id from app.purchase_orders order by id desc limit 1")
code=$(post --data-urlencode "supplier_id=$SUP" --data-urlencode "premises_id=1" --data-urlencode "approve=1" --data-urlencode "shipping_cost=100" \
  --data-urlencode "lines[n1][item_id]=36" --data-urlencode "lines[n1][qty_ordered]=1000" --data-urlencode "lines[n1][purchase_unit_code]=mL" --data-urlencode "lines[n1][unit_price]=0.5" \
  --data-urlencode "lines[n2][item_id]=38" --data-urlencode "lines[n2][qty_ordered]=1000" --data-urlencode "lines[n2][purchase_unit_code]=mL" --data-urlencode "lines[n2][unit_price]=0.5" "$U/purchase-orders/save")
PO=$(sql "select max(id) from app.purchase_orders where status='open'"); L1=$(sql "select id from app.purchase_order_lines where purchase_order_id=$PO and item_id=36"); L2=$(sql "select id from app.purchase_order_lines where purchase_order_id=$PO and item_id=38")
check "an open order with \$100.00 shipping ($code)" "[ $code = 200 ] && [ \$(sql \"select shipping_cost from app.purchase_orders where id=$PO\") = 100.00 ]"
LOC=$(sql "select id from app.locations where premises_id=1 and active order by (kind='receiving') desc, id limit 1")
H=(--data-urlencode "purchase_order_id=$PO" --data-urlencode "premises_id=1" --data-urlencode "receiving_location_id=$LOC" --data-urlencode "received_at=2026-12-16T15:00" --data-urlencode "receive=1")
line() { echo --data-urlencode "lines[$1][item_id]=$2" --data-urlencode "lines[$1][purchase_order_line_id]=$3" --data-urlencode "lines[$1][qty_received]=$4" --data-urlencode "lines[$1][purchase_unit_code]=mL" --data-urlencode "lines[$1][unit_price]=0.5"; }
lotvalue() { sql "select string_agg(round(rl.qty_base * l.unit_cost_base, 2)::text, ',' order by rl.line_no) from app.goods_receipt_lines rl join app.lots l on l.id = rl.lot_id where rl.goods_receipt_id=$1"; }
txvalue() { sql "select string_agg(round(t.qty_base * t.unit_cost_base, 2)::text, ',' order by rl.line_no) from app.goods_receipt_lines rl join app.inventory_transactions t on t.lot_id = rl.lot_id and t.txn_type='receipt' where rl.goods_receipt_id=$1" 2>/dev/null; }

# A quarter of line 1: $125 of the order's $1,000, so $12.50 of the shipping.
code=$(post "${H[@]}" $(line n1 36 $L1 250) "$U/receipts/save"); R1=$(sql "select max(id) from app.goods_receipts")
check "a part receipt takes its share of the shipping by value: \$12.50 ($code)" "[ $code = 200 ] && [ \"\$(sql \"select status || '|' || shipping_cost from app.goods_receipts where id=$R1\")\" = 'posted|12.50' ] && [ \$(sql \"select shipping_cost from app.goods_receipt_lines where goods_receipt_id=$R1\") = 12.50 ]"
check "its lot costs the goods plus the shipping: \$137.50" "[ \"\$(lotvalue $R1)\" = 137.50 ]"
check "the receipt line keeps the purchase price" "[ \$(sql \"select round(qty_base * unit_cost_base, 2) from app.goods_receipt_lines where goods_receipt_id=$R1\") = 125.00 ]"
check "the journal and the draft bill are both for \$137.50" "[ \"\$(sql \"select string_agg(kind || ':' || amount, ',' order by kind) from app.accounting_events where source_type='goods_receipt' and source_id=$R1\")\" = 'bill:137.50,journal:137.50' ]"
check "the bill has a shipping line for \$12.50 on the accrual" "[ \"\$(sql \"select l->>'amount' || '|' || (l->>'role') from app.accounting_events e, jsonb_array_elements(e.payload->'lines') l where e.event_key='goods_receipt:$R1:bill' and l->>'description' like 'Shipping%'\")\" = '12.50|goods_received_not_invoiced' ]"
check "the journal's inventory line says how much is shipping" "[ \"\$(sql \"select l->>'debit' || '|' || (l->>'shipping') from app.accounting_events e, jsonb_array_elements(e.payload->'lines') l where e.event_key='goods_receipt:$R1' and l->>'debit' <> '0.00'\")\" = '137.50|12.50' ]"
curl -s -b $P "$U/receipts/$R1" > $T/rv.html; curl -s -b $P "$U/purchase-orders/$PO" > $T/pv.html
check "the receipt and the order show it" "grep -q 'id=\"receipt-view-shipping\">\\\$12.50' $T/rv.html && grep -q '+ \\\$12.50 shipping' $T/rv.html && grep -q '(\\\$12.50 in lot costs so far)' $T/pv.html"

# The rest of the order: the remaining $87.50, spread 375 : 500.
code=$(post "${H[@]}" $(line n1 36 $L1 750) $(line n2 38 $L2 1000) "$U/receipts/save"); R2=$(sql "select max(id) from app.goods_receipts")
check "the receipt that completes the order takes the rest: \$87.50 as 37.50 and 50.00 ($code)" "[ $code = 200 ] && [ $R2 != $R1 ] && [ \$(sql \"select shipping_cost from app.goods_receipts where id=$R2\") = 87.50 ] && [ \"\$(sql \"select string_agg(shipping_cost::text, ',' order by line_no) from app.goods_receipt_lines where goods_receipt_id=$R2\")\" = '37.50,50.00' ]"
check "its lots cost \$412.50 and \$550.00" "[ \"\$(lotvalue $R2)\" = '412.50,550.00' ]"
check "the order is closed and all \$100.00 of its shipping is in lot costs" "[ \"\$(sql \"select po.status || '|' || (select sum(shipping_cost) from app.goods_receipts where purchase_order_id=po.id and status='posted') from app.purchase_orders po where po.id=$PO\")\" = 'closed|100.00' ]"
check "its journal and draft bill are both for \$962.50" "[ \"\$(sql \"select string_agg(kind || ':' || amount, ',' order by kind) from app.accounting_events where source_type='goods_receipt' and source_id=$R2\")\" = 'bill:962.50,journal:962.50' ]"

# A receipt with no order has no shipping.
code=$(post --data-urlencode "supplier_id=$SUP" --data-urlencode "premises_id=1" --data-urlencode "receiving_location_id=$LOC" --data-urlencode "received_at=2026-12-16T16:00" --data-urlencode "receive=1" \
  --data-urlencode "lines[n1][item_id]=36" --data-urlencode "lines[n1][qty_received]=100" --data-urlencode "lines[n1][purchase_unit_code]=mL" --data-urlencode "lines[n1][unit_price]=0.5" "$U/receipts/save"); R3=$(sql "select max(id) from app.goods_receipts")
check "a receipt with no order takes no shipping ($code)" "[ $code = 200 ] && [ $R3 != $R2 ] && [ \"\$(sql \"select status || '|' || shipping_cost from app.goods_receipts where id=$R3\")\" = 'posted|0.00' ] && [ \"\$(lotvalue $R3)\" = 50.00 ]"
# Looking at inventory: the unit cost without the shipping and with it, on the lot and on the On hand screen.
LOT1=$(sql "select lot_id from app.goods_receipt_lines where goods_receipt_id=$R1"); LOT3=$(sql "select lot_id from app.goods_receipt_lines where goods_receipt_id=$R3")
curl -s -b $P "$U/lots/$LOT1" > $T/lot.html; curl -s -b $P "$U/lots/$LOT3" > $T/lot3.html
cost() { grep -o "id=\"$2\"[^>]*>[^<]*" $1 | head -1 | sed 's/.*>//'; }
check "the lot shows its unit cost without shipping (\$0.5000 / mL) and with it (\$0.5500 / mL), in the item's stock unit" "[ \"\$(cost $T/lot.html lot-view-cost)\" = '\$0.5000 / mL' ] && [ \"\$(cost $T/lot.html lot-view-cost-with-shipping)\" = '\$0.5500 / mL' ]"
check "a lot with no shipping shows the same cost twice" "[ \"\$(cost $T/lot3.html lot-view-cost)\" = '\$0.5000 / mL' ] && [ \"\$(cost $T/lot3.html lot-view-cost-with-shipping)\" = '\$0.5000 / mL' ]"
curl -s -b $P "$U/inventory/materials?q=$(sql "select lot_number from app.lots where id=$LOT1")" > $T/inv.html
LOCID=$LOC
check "the On hand screen has both columns, and the lot's row both costs" "grep -q 'With shipping' $T/inv.html && [ \"\$(cost $T/inv.html inventory-lot-row-36-$LOT1-$LOCID-unit-cost)\" = '\$0.5000 / mL' ] && [ \"\$(cost $T/inv.html inventory-lot-row-36-$LOT1-$LOCID-unit-cost-shipped)\" = '\$0.5500 / mL' ]"
WANT=$(sql "select '\$' || to_char(sum(qty_on_hand * unit_cost_base) / sum(qty_on_hand) / 1000, 'FM999990.0000') || ' / mL' from app.v_lot_balances where item_id=36")
check "the item's row averages what is on hand: with shipping $WANT, less without" "[ \"\$(cost $T/inv.html inventory-item-row-36-unit-cost-shipped)\" = \"\$WANT\" ] && [ \"\$(cost $T/inv.html inventory-item-row-36-unit-cost)\" != \"\$WANT\" ] && [ -n \"\$(cost $T/inv.html inventory-item-row-36-unit-cost)\" ]"
check "no PHP errors were logged" "! grep -qiE 'warning|fatal|notice|deprecated' $T/php.log"
[ $fail = 0 ] || grep -iE 'warning|fatal|notice' $T/php.log | head -5
echo "passed $pass, failed $fail"
