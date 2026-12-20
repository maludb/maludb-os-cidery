#!/usr/bin/env bash
# Proves the outbox's documents (db/039, docs/23-accounting-outbox.md) under php -S on a scratch database: a receipt
# posted through the screens writes its journal AND the draft bill that clears it (same amount, the supplier's units
# where they multiply out); a shipment against a priced customer order writes a draft invoice, and its reversal the
# event that takes it back; what makes none; the database's refusals; the API's kinds; the backfill.
# Reads DB_NAME and APP_INTERNAL_PORT from config/.env (a scratch checkout's — it refuses the live database).
# The receipt's lines are items 36 and 38 by the mL, as on the copy of the live data this was written against. There
# are no finished goods on that data, so the shipment is put there by SQL and the event function called as
# removals_post() calls it; posting a removal through the screen is not exercised here.
set -u
cd "$(dirname "$0")/.."
PORT=$(grep -E '^APP_INTERNAL_PORT=' config/.env | cut -d= -f2); DB=$(grep -E '^DB_NAME=' config/.env | cut -d= -f2)
case "$DB" in *_dev|*_prove*) ;; *) echo "refusing to run against $DB: a proof writes — only a *_dev or *_prove* database" >&2; exit 2;; esac
PGPW=$(grep -E '^DB_PASSWORD=' config/.env | cut -d= -f2-); PGU=$(grep -E '^DB_USER=' config/.env | cut -d= -f2-)
pass=0; fail=0
check(){ if eval "$2"; then pass=$((pass+1)); echo "ok   $1"; else fail=$((fail+1)); echo "FAIL $1"; fi; }
sql() { PGPASSWORD=$PGPW psql -h 127.0.0.1 -U "$PGU" -d "$DB" -At -c "$1" 2>&1; }
T=$(mktemp -d)
HASH=$(php -r "echo password_hash('owner-dev-password', PASSWORD_BCRYPT, ['cost' => 10]);")
sql "INSERT INTO app.users (email, display_name, password_hash, role, roles, status, email_verified_at)
     SELECT 'a-' || k || '@cidery.test', 'AO ' || k, '$HASH', k, ARRAY[k], 'active', now() FROM unnest(ARRAY['admin']) k
     ON CONFLICT ((lower(email))) DO UPDATE SET password_hash = EXCLUDED.password_hash, roles = EXCLUDED.roles, status='active'" >/dev/null
( exec php -S 127.0.0.1:$PORT -t html html/_router.php >$T/php.log 2>&1 ) &
trap 'pkill -f "php -S 127.0.0.1:$PORT" 2>/dev/null; rm -rf $T' EXIT
sleep 1.5; U="http://127.0.0.1:$PORT"; P=$T/jar
t=$(curl -s -b $P -c $P $U/login | grep -o 'name="csrf_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
curl -s -o /dev/null -b $P -c $P -X POST --data-urlencode "csrf_token=$t" --data-urlencode "email=a-admin@cidery.test" --data-urlencode "password=owner-dev-password" $U/login
CSRF=$(curl -s -b $P "$U/settings/profile" | grep -o 'name="csrf_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
post() { curl -s -o $T/out.html -D $T/hdr -w '%{http_code}' -b $P -H 'HX-Request: true' -X POST --data-urlencode "csrf_token=$CSRF" "$@"; }
ev() { sql "select count(*) from app.accounting_events where $1"; }
one() { sql "select $1 from app.accounting_events where event_key='$2'"; }
run() { php -r 'require "app/bootstrap.php"; $p = db(); $p->beginTransaction(); '"$1"' $p->commit();'; }

echo "== a receipt: its journal and its draft bill"
SUP=$(sql "select supplier_id from app.purchase_orders order by id desc limit 1")
curl -s -o /dev/null -b $P -H 'HX-Request: true' -X POST --data-urlencode "csrf_token=$CSRF" --data-urlencode "supplier_id=$SUP" --data-urlencode "premises_id=1" --data-urlencode "approve=1" \
  --data-urlencode "lines[n1][item_id]=36" --data-urlencode "lines[n1][qty_ordered]=1000" --data-urlencode "lines[n1][purchase_unit_code]=mL" --data-urlencode "lines[n1][unit_price]=0.5" \
  --data-urlencode "lines[n2][item_id]=38" --data-urlencode "lines[n2][qty_ordered]=1000" --data-urlencode "lines[n2][purchase_unit_code]=mL" --data-urlencode "lines[n2][unit_price]=0.333333" "$U/purchase-orders/save"
PO=$(sql "select max(id) from app.purchase_orders where status='open'"); L1=$(sql "select id from app.purchase_order_lines where purchase_order_id=$PO and item_id=36"); L2=$(sql "select id from app.purchase_order_lines where purchase_order_id=$PO and item_id=38")
LOC=$(sql "select id from app.locations where premises_id=1 and active order by (kind='receiving') desc, id limit 1")
H=(--data-urlencode "purchase_order_id=$PO" --data-urlencode "premises_id=1" --data-urlencode "receiving_location_id=$LOC" --data-urlencode "received_at=2026-12-16T15:00" --data-urlencode "delivery_note_ref=DN-7781")
line() { echo --data-urlencode "lines[$1][item_id]=$2" --data-urlencode "lines[$1][purchase_order_line_id]=$3" --data-urlencode "lines[$1][qty_received]=$4" --data-urlencode "lines[$1][purchase_unit_code]=mL" --data-urlencode "lines[$1][unit_price]=$5"; }
B0=$(ev "kind='bill'")
code=$(post "${H[@]}" $(line n1 36 $L1 400 0.5) "$U/receipts/save"); D=$(sql "select max(id) from app.goods_receipts")
check "a draft receipt writes no bill ($code)" "[ \$(sql \"select status from app.goods_receipts where id=$D\") = draft ] && [ \$(ev \"kind='bill'\") = $B0 ]"
code=$(post "${H[@]}" $(line n1 36 $L1 250 0.5) $(line n2 38 $L2 1000 0.333333) --data-urlencode "receive=1" "$U/receipts/save"); R=$(sql "select max(id) from app.goods_receipts")
NUM=$(sql "select number from app.goods_receipts where id=$R"); K=goods_receipt:$R
check "a posted receipt writes the journal and one bill, $K:bill ($code)" "[ \$(sql \"select status from app.goods_receipts where id=$R\") = posted ] && [ \$(ev \"kind='bill'\") = $((B0+1)) ] && [ \"\$(one kind $K:bill)\" = bill ] && [ \"\$(one kind $K)\" = journal ]"
check "the bill is for exactly what the journal accrued" "[ -n \"\$(one amount $K)\" ] && [ \"\$(one amount $K:bill)\" = \"\$(one amount $K)\" ] && [ \"\$(one \"payload->>'clears'\" $K:bill)\" = $K ] && [ \$(one id $K) -lt \$(one id $K:bill) ]"
check "it is a draft, to the supplier, dated the receipt, carrying the order and the delivery note" "[ \"\$(one \"(payload->>'draft') || '|' || (payload->'party'->>'ref') || '|' || (payload->>'date') || '|' || (payload->>'reference') || '|' || (payload->>'delivery_note') || '|' || (payload->'document'->>'number')\" $K:bill)\" = \"true|supplier:$SUP|2026-12-16|\$(sql \"select number from app.purchase_orders where id=$PO\")|DN-7781|$NUM\" ]"
check "every line clears goods received not invoiced; quantity × price is the amount; the lot is named" "[ \"\$(sql \"select count(*) || '|' || count(*) filter (where l->>'role'='goods_received_not_invoiced' and round((l->>'quantity')::numeric * (l->>'unit_price')::numeric, 2) = (l->>'amount')::numeric and l->'lot'->>'number' is not null and l->>'unit'='mL') from app.accounting_events e, jsonb_array_elements(e.payload->'lines') l where e.event_key='$K:bill'\")\" = '2|2' ]"
check "the supplier's party event comes before the bill" "[ \$(sql \"select min(id) from app.accounting_events where source_type='supplier' and source_id=$SUP\") -lt \$(one id $K:bill) ]"
B1=$(ev "kind='bill'"); run "var_export(accounting_receipt_bill_event(\$p, $R));" >$T/again
check "writing it again changes nothing" "[ \"\$(cat $T/again)\" = NULL ] && [ \$(ev \"kind='bill'\") = $B1 ]"

echo "== a shipment against a customer order: the draft invoice"
ADMIN=$(sql "select id from app.users where email='a-admin@cidery.test'"); LOT=$(sql "select min(id) from app.lots")
sql "insert into app.customers (name, kind) values ('PROVE Tap Room', 'retailer'), ('PROVE Walk-in', 'consumer')" >/dev/null
CUS=$(sql "select id from app.customers where name='PROVE Tap Room'")
sql "insert into app.products (code, name, status) values ('PRV-DRY', 'PROVE Dry Cider', 'active')" >/dev/null; PR=$(sql "select id from app.products where code='PRV-DRY'")
FG=($(sql "select id from app.items where item_class='finished_good' and id not in (select finished_item_id from app.packaging_configurations) order by id limit 2"))
sql "insert into app.packaging_configurations (product_id, finished_item_id, name, package_kind, fill_volume_l) values ($PR, ${FG[0]}, '12 oz can', 'can', 0.355), ($PR, ${FG[1]}, '1/6 bbl keg', 'keg', 19.5)" >/dev/null
PC1=$(sql "select id from app.packaging_configurations where product_id=$PR and name='12 oz can'"); PC2=$(sql "select id from app.packaging_configurations where product_id=$PR and name<>'12 oz can'")
sql "insert into app.sales_orders (number, customer_id, premises_id, status, requested_on, customer_reference, created_by) values ('SO-PROVE-1', $CUS, 1, 'confirmed', current_date, 'TAP-PO-55', $ADMIN)" >/dev/null; SO=$(sql "select id from app.sales_orders where number='SO-PROVE-1'")
sql "insert into app.sales_order_lines (sales_order_id, line_no, packaging_configuration_id, units_ordered, unit_price) values ($SO, 1, $PC1, 480, 1.89), ($SO, 2, $PC2, 4, 95.00), ($SO, 3, $PC1, 24, 0)" >/dev/null
SL() { sql "select id from app.sales_order_lines where sales_order_id=$SO and line_no=$1"; }
removal() { sql "insert into app.removals (number, premises_id, direction, destination_kind, customer_id, removed_at, status, sales_order_id, created_by) values ('$1', 1, '$2', '$3', $4, '2026-12-17 14:00-05', '$5', $6, $ADMIN) returning id" | head -1; }
RM=$(removal RM-PROVE-1 out tax_paid_sale $CUS posted $SO)
sql "insert into app.removal_lines (removal_id, lot_id, units, volume_l, sales_order_line_id) values ($RM, $LOT, 200, 71, $(SL 1)), ($RM, $LOT, 40, 14.2, $(SL 1)), ($RM, $LOT, 2, 39, $(SL 2)), ($RM, $LOT, 24, 8.5, $(SL 3))" >/dev/null
run "var_export(accounting_removal_invoice_event(\$p, $RM, $ADMIN));" >$T/inv; IK=removal:$RM:invoice
check "one invoice event, $IK, a draft, to the customer" "[ \"\$(one \"kind || '|' || (payload->>'draft') || '|' || (payload->'party'->>'ref') || '|' || (payload->>'date')\" $IK)\" = \"invoice|true|customer:$CUS|2026-12-17\" ]"
check "one line per order line shipped, units × the order's price, to sales revenue; the free line is left out" "[ \"\$(sql \"select string_agg((l->>'quantity') || 'x' || (l->>'unit_price') || '=' || (l->>'amount') || '>' || (l->>'role'), ' ' order by (l->>'order_line')::int) from app.accounting_events e, jsonb_array_elements(e.payload->'lines') l where e.event_key='$IK'\")\" = '240x1.89=453.60>sales_revenue 2x95.00=190.00>sales_revenue' ]"
check "its total is the lines'; it carries the customer's own reference and the order" "[ \"\$(one \"amount || '|' || (payload->>'total') || '|' || (payload->>'reference') || '|' || (payload->'order'->>'number') || '|' || (payload->'document'->>'number')\" $IK)\" = '643.60|643.60|TAP-PO-55|SO-PROVE-1|RM-PROVE-1' ]"
check "the customer's party event comes before the invoice" "[ \$(sql \"select min(id) from app.accounting_events where source_type='customer' and source_id=$CUS\") -lt \$(one id $IK) ]"
I1=$(ev "kind='invoice'"); run "var_export(accounting_removal_invoice_event(\$p, $RM, $ADMIN));" >$T/again
check "writing it again changes nothing" "[ \"\$(cat $T/again)\" = NULL ] && [ \$(ev \"kind='invoice'\") = $I1 ]"
RN=$(removal RM-PROVE-2 out tax_paid_sale $CUS posted NULL); sql "insert into app.removal_lines (removal_id, lot_id, units, volume_l) values ($RN, $LOT, 10, 3.5)" >/dev/null
RD=$(removal RM-PROVE-3 out destroyed NULL posted NULL); sql "insert into app.removal_lines (removal_id, lot_id, units, volume_l) values ($RD, $LOT, 5, 1.7)" >/dev/null
RF=$(removal RM-PROVE-4 out tax_paid_sale $CUS draft $SO); sql "insert into app.removal_lines (removal_id, lot_id, units, volume_l, sales_order_line_id) values ($RF, $LOT, 10, 3.5, $(SL 1))" >/dev/null
RC=$(removal RM-PROVE-5 in return_from_customer $CUS posted $SO); sql "insert into app.removal_lines (removal_id, lot_id, units, volume_l, sales_order_line_id) values ($RC, $LOT, 10, 3.5, $(SL 1))" >/dev/null
run "var_export([accounting_removal_invoice_event(\$p, $RN), accounting_removal_invoice_event(\$p, $RD), accounting_removal_invoice_event(\$p, $RF), accounting_removal_invoice_event(\$p, $RC)]);" >$T/none
check "no invoice: a removal with no order, a destruction, a draft, a customer's return of goods" "[ \$(ev \"kind='invoice'\") = $I1 ] && [ \$(grep -c NULL $T/none) = 4 ]"

echo "== the shipment reversed"
RV=$(removal RM-PROVE-6 in return_from_customer $CUS posted $SO); sql "update app.removals set status='reversed', reversed_by_id=$RV where id=$RM" >/dev/null
run "var_export(accounting_removal_invoice_event(\$p, $RV, $ADMIN, ['id' => $RM, 'number' => 'RM-PROVE-1']));" >$T/rev
check "the reversal writes the event that takes the invoice back, linked to it, for the same amount" "[ \"\$(one \"kind || '|' || amount || '|' || reverses_event_id || '|' || (payload->>'reverses') || '|' || (payload->'document'->>'number') || '|' || (payload->'party'->>'ref')\" $IK:reversal)\" = \"invoice|643.60|\$(one id $IK)|$IK|RM-PROVE-6|customer:$CUS\" ]"
run "var_export([accounting_removal_invoice_event(\$p, $RV, $ADMIN, ['id' => $RM, 'number' => 'RM-PROVE-1']), accounting_removal_invoice_event(\$p, $RC, $ADMIN, ['id' => $RN, 'number' => 'RM-PROVE-2'])]);" >$T/again
check "once only; and reversing a removal that made no invoice writes nothing" "[ \$(grep -c NULL $T/again) = 2 ] && [ \$(ev \"kind='invoice'\") = $((I1+1)) ]"

echo "== the database's own refusals"
bad() { sql "insert into app.accounting_events (event_key, kind, source_type, source_id, occurred_on, amount, payload) values ('prove:$1', '$2', 'prove', 1, current_date, $3, '$4')"; }
check "a document whose lines do not add up to its amount" "bad sum bill 11 '{\"total\":\"11.00\",\"party\":{\"ref\":\"supplier:$SUP\"},\"lines\":[{\"role\":\"goods_received_not_invoiced\",\"quantity\":\"2\",\"unit_price\":\"5\",\"amount\":\"10.00\"}]}' | grep -q 'does not add up'"
check "a line whose quantity × price is not its amount" "bad line bill 10 '{\"total\":\"10.00\",\"party\":{\"ref\":\"supplier:$SUP\"},\"lines\":[{\"role\":\"goods_received_not_invoiced\",\"quantity\":\"3\",\"unit_price\":\"3.33\",\"amount\":\"10.00\"}]}' | grep -q 'quantity × unit price'"
check "a bill that names no supplier, an invoice that names a supplier" "bad party bill 10 '{\"total\":\"10.00\",\"lines\":[{\"role\":\"goods_received_not_invoiced\",\"quantity\":\"1\",\"unit_price\":\"10\",\"amount\":\"10.00\"}]}' | grep -q 'must name its supplier' && bad party2 invoice 10 '{\"total\":\"10.00\",\"party\":{\"ref\":\"supplier:$SUP\"},\"lines\":[{\"role\":\"sales_revenue\",\"quantity\":\"1\",\"unit_price\":\"10\",\"amount\":\"10.00\"}]}' | grep -q 'must name its customer'"
check "an unknown role; a document with no amount; a journal still has to balance" "bad role invoice 10 '{\"total\":\"10.00\",\"party\":{\"ref\":\"customer:$CUS\"},\"lines\":[{\"role\":\"petty_cash\",\"quantity\":\"1\",\"unit_price\":\"10\",\"amount\":\"10.00\"}]}' | grep -q 'unknown role' && bad null invoice NULL '{}' | grep -qE 'needs at least one line|accounting_events_amount_check' && bad jr journal 10 '{\"lines\":[{\"role\":\"inventory_juice\",\"debit\":\"10.00\",\"credit\":\"0.00\"},{\"role\":\"goods_received_not_invoiced\",\"debit\":\"0.00\",\"credit\":\"9.00\"}]}' | grep -q 'does not balance'"

echo "== the API and the backfill"
TOKEN=$(php scripts/accounting-token.php mint "prove-documents" | grep -o 'cidacct_[a-f0-9]*' | head -1)
api() { curl -s -H "Authorization: Bearer $TOKEN" "$U/api/v1/accounting/$1"; }
check "events?kind=bill and kind=invoice answer only those; an unknown kind is refused" "[ \"\$(api 'events?kind=bill&limit=500' | python3 -c \"import json,sys; e=json.load(sys.stdin)['events']; print(len(e), {x['kind'] for x in e})\")\" = \"$B1 {'bill'}\" ] && [ \"\$(api 'events?kind=invoice' | python3 -c \"import json,sys; e=json.load(sys.stdin)['events']; print(len(e), e[0]['amount'], e[1]['reverses_event_id'] == e[0]['id'])\")\" = '2 643.60 True' ] && api 'events?kind=memo' | grep -q 'party, journal, bill or invoice'"
check "roles: goods received not invoiced and sales revenue are in use" "[ \"\$(api roles | python3 -c \"import json,sys; r={x['role']: x['used'] for x in json.load(sys.stdin)['roles']}; print(r['goods_received_not_invoiced'], r['sales_revenue'], r['excise_tax'])\")\" = 'True True False' ]"
sql "update app.removals set status='posted', reversed_by_id=null where id=$RM" >/dev/null
RB=$(removal RM-PROVE-7 out export $CUS posted $SO); sql "insert into app.removal_lines (removal_id, lot_id, units, volume_l, sales_order_line_id) values ($RB, $LOT, 1, 19.5, $(SL 2))" >/dev/null
php scripts/accounting-outbox.php backfill >$T/bf 2>&1
check "backfill: a bill for every posted receipt worth something, an invoice for the shipment that had none" "[ \$(sql \"select count(*) from app.accounting_events j where j.kind='journal' and j.source_type='goods_receipt' and not exists (select 1 from app.accounting_events b where b.event_key = j.event_key || ':bill' and b.amount = j.amount)\") = 0 ] && [ \"\$(one amount removal:$RB:invoice)\" = 95.00 ] && grep -q ' 1 draft invoice event' $T/bf"
php scripts/accounting-outbox.php backfill >$T/bf 2>&1
check "and nothing the second time" "grep -q 'Receipts: 0 journal event(s) and 0 draft bill event(s) written. Shipments against orders: 0 draft invoice' $T/bf"
check "no PHP errors" "! grep -qiE 'fatal|warning|notice|deprecated' $T/php.log"
echo; echo "$pass passed, $fail failed"; [ $fail = 0 ]
