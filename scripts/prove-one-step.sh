#!/usr/bin/env bash
# Proves the one-step buttons on transfers and customer orders under php -S on a scratch database: the primary
# button beside Save as Draft, a draft still a draft, the document finished in the same step (stock moved; order
# confirmed), what is logged, a draft finished from its edit form, the refusals leaving nothing behind. The press
# run posts in one step from a seeded fruit lot; the packaging run form is checked for the button and a refused save
# only (posting one needs a batch in a vessel, which this data does not have).
# Reads DB_NAME and APP_INTERNAL_PORT from config/.env (a scratch checkout's — it refuses the live database).
# It seeds a second location, a customer, a packaging format and a released fruit lot, and moves a lot the copy of
# the live data holds.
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
     SELECT 'o-' || k || '@cidery.test', 'OS ' || k, '$HASH', k, ARRAY[k], 'active', now() FROM unnest(ARRAY['inventory','sales','processing','packaging','viewer']) k
     ON CONFLICT ((lower(email))) DO UPDATE SET password_hash = EXCLUDED.password_hash, roles = EXCLUDED.roles, status='active'" >/dev/null
sql "INSERT INTO app.locations (premises_id, name, kind, tax_state) SELECT 1, 'One Step Proof Store', 'cellar', (select tax_state from app.locations order by id limit 1) WHERE NOT EXISTS (SELECT 1 FROM app.locations WHERE name='One Step Proof Store');
     INSERT INTO app.customers (name, kind, default_destination) SELECT 'One Step Proof Customer', (select coalesce((select kind from app.customers limit 1), 'distributor')), 'tax_paid_sale' WHERE NOT EXISTS (SELECT 1 FROM app.customers WHERE name='One Step Proof Customer');
     INSERT INTO app.packaging_configurations (product_id, finished_item_id, name, package_kind, fill_volume_l, units_per_case)
       SELECT (select id from app.products where status='active' order by id limit 1), (select id from app.items where item_class='finished_good' order by id limit 1), 'One Step Proof Can', 'can', 0.355, 24
       WHERE NOT EXISTS (SELECT 1 FROM app.packaging_configurations WHERE name='One Step Proof Can');
     INSERT INTO app.items (code, name, item_class, base_unit_code) SELECT 'OSFRUIT', 'One Step Proof Apples', 'fruit', 'kg' WHERE NOT EXISTS (SELECT 1 FROM app.items WHERE code='OSFRUIT');
     INSERT INTO app.lots (lot_number, item_id, premises_id, quality_status, unit_cost_base, source_kind) SELECT 'L-OS-FRUIT', (select id from app.items where code='OSFRUIT'), 1, 'released', 0.5, (select source_kind from app.lots limit 1) WHERE NOT EXISTS (SELECT 1 FROM app.lots WHERE lot_number='L-OS-FRUIT');
     INSERT INTO app.inventory_balances (item_id, lot_id, location_id, qty_on_hand) SELECT l.item_id, l.id, (select id from app.locations order by id limit 1), 1000 FROM app.lots l WHERE lot_number='L-OS-FRUIT' AND NOT EXISTS (SELECT 1 FROM app.inventory_balances b WHERE b.lot_id=l.id)" >/dev/null
php -S 127.0.0.1:$PORT -t html html/_router.php >$T/php.log 2>&1 & PHP_PID=$!
trap 'kill $PHP_PID 2>/dev/null; rm -rf $T' EXIT
sleep 1.5; U="http://127.0.0.1:$PORT"
login() { local jar=$T/jar-$1; local t; t=$(curl -s -b $jar -c $jar $U/login | grep -o 'name="csrf_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
  curl -s -o /dev/null -b $jar -c $jar -X POST --data-urlencode "csrf_token=$t" --data-urlencode "email=o-$1@cidery.test" --data-urlencode "password=owner-dev-password" $U/login; }
for who in inventory sales processing packaging viewer; do login $who; done
as() { P=$T/jar-$1; CSRF=$(curl -s -b $P "$U/settings/profile" | grep -o 'name="csrf_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//'); }
post() { curl -s -o $T/out.html -D $T/hdr -w '%{http_code}' -b $P -H 'HX-Request: true' -X POST --data-urlencode "csrf_token=$CSRF" "$@"; }
goes() { grep -i '^hx-location' $T/hdr | sed 's/[\\]//g' | grep -q "$1"; }

echo "== transfers"
as inventory
FROM=$(sql "select location_id from app.inventory_balances where qty_on_hand >= 10 order by qty_on_hand desc limit 1"); TO=$(sql "select id from app.locations where name='One Step Proof Store'")
LOT=$(sql "select lot_id from app.inventory_balances where location_id=$FROM and qty_on_hand >= 10 order by qty_on_hand desc limit 1"); ITEM=$(sql "select item_id from app.lots where id=$LOT")
bal() { sql "select coalesce((select qty_on_hand from app.inventory_balances where lot_id=$LOT and location_id=$1), 0)::numeric(12,2)"; }
H=(--data-urlencode "from_location_id=$FROM" --data-urlencode "to_location_id=$TO" --data-urlencode "transferred_at=2026-12-16T16:00")
ln() { echo --data-urlencode "lines[n1][item_id]=$ITEM" --data-urlencode "lines[n1][lot_id]=$LOT" --data-urlencode "lines[n1][qty]=$1"; }
curl -s -b $P "$U/transfers/new" > $T/form.html
check "the transfer form offers Save and Transfer beside Save as Draft" "grep -q 'id=\"transfer-form-post-btn\"' $T/form.html && grep -q 'name=\"post\" value=\"1\"' $T/form.html && grep -q 'Save as Draft' $T/form.html && grep -q 'Save and Transfer' $T/form.html"
B0=$(bal $TO)
code=$(post "${H[@]}" $(ln 3) "$U/transfers/save"); D=$(sql "select max(id) from app.inventory_transfers")
check "Save as Draft still makes a draft and moves nothing ($code)" "[ $code = 200 ] && [ \$(sql \"select status from app.inventory_transfers where id=$D\") = draft ] && [ \$(bal $TO) = $B0 ]"
F0=$(bal $FROM)
code=$(post "${H[@]}" $(ln 4) --data-urlencode "post=1" "$U/transfers/save"); X=$(sql "select max(id) from app.inventory_transfers")
check "Save and Transfer posts in one step ($code)" "[ $code = 200 ] && [ $X != $D ] && [ \$(sql \"select status from app.inventory_transfers where id=$X\") = posted ]"
check "the stock moved: 4 out of the source, 4 into the destination" "[ \$(echo \"$F0 - \$(bal $FROM)\" | bc) = 4.00 ] && [ \$(echo \"\$(bal $TO) - $B0\" | bc) = 4.00 ]"
check "created and posted are both logged, in order" "[ \"\$(sql \"select string_agg(action, ',' order by id) from app.activity_log where entity_type='transfer' and entity_id=$X and action in ('transfer_created','transfer_posted')\")\" = 'transfer_created,transfer_posted' ]"
check "it sends the person to the transfer" "goes /transfers/$X"
code=$(post --data-urlencode "id=$D" "${H[@]}" $(ln 3) --data-urlencode "post=1" "$U/transfers/save")
check "a draft is posted from its edit form ($code)" "[ $code = 200 ] && [ \$(sql \"select status from app.inventory_transfers where id=$D\") = posted ] && [ \$(echo \"\$(bal $TO) - $B0\" | bc) = 7.00 ]"
N=$(sql "select count(*) from app.inventory_transfers"); F1=$(bal $FROM)
code=$(post "${H[@]}" $(ln 999999) --data-urlencode "post=1" "$U/transfers/save")
check "more than is on hand: refused, nothing saved or moved ($code)" "[ $code = 422 ] && [ \$(sql \"select count(*) from app.inventory_transfers\") = $N ] && [ \$(bal $FROM) = $F1 ]"
as viewer
code=$(post "${H[@]}" $(ln 1) --data-urlencode "post=1" "$U/transfers/save")
check "a viewer cannot transfer ($code)" "[ $code = 403 ] && [ \$(sql \"select count(*) from app.inventory_transfers\") = $N ]"

echo "== customer orders"
as sales
CUST=$(sql "select id from app.customers where name='One Step Proof Customer'"); PC=$(sql "select id from app.packaging_configurations where name='One Step Proof Can'")
O=(--data-urlencode "customer_id=$CUST" --data-urlencode "premises_id=1" --data-urlencode "destination_kind=tax_paid_sale" --data-urlencode "ordered_on=2026-12-16" --data-urlencode "requested_on=2026-12-20")
ol() { echo --data-urlencode "lines[n1][packaging_configuration_id]=$PC" --data-urlencode "lines[n1][units_ordered]=$1" --data-urlencode "lines[n1][unit_price]=2.5"; }
curl -s -b $P "$U/orders/new" > $T/form.html
check "the order form offers Save and Confirm beside Save as Draft" "grep -q 'id=\"order-form-confirm-btn\"' $T/form.html && grep -q 'name=\"confirm\" value=\"1\"' $T/form.html && grep -q 'Save as Draft' $T/form.html"
code=$(post "${O[@]}" $(ol 24) "$U/orders/save"); OD=$(sql "select max(id) from app.sales_orders")
check "Save as Draft still makes a draft ($code)" "[ $code = 200 ] && [ \$(sql \"select status from app.sales_orders where id=$OD\") = draft ]"
code=$(post "${O[@]}" $(ol 48) --data-urlencode "confirm=1" "$U/orders/save"); OC=$(sql "select max(id) from app.sales_orders")
check "Save and Confirm confirms in one step, by the person saving ($code)" "[ $code = 200 ] && [ $OC != $OD ] && [ \"\$(sql \"select status || '|' || (confirmed_by = created_by) || '|' || (confirmed_at is not null) from app.sales_orders where id=$OC\")\" = 'confirmed|true|true' ]"
check "created and confirmed are both logged, in order" "[ \"\$(sql \"select string_agg(action, ',' order by id) from app.activity_log where entity_type='sales_order' and entity_id=$OC and action in ('order_created','order_confirmed')\")\" = 'order_created,order_confirmed' ]"
check "it sends the person to the order, which says confirmed" "goes /orders/$OC && curl -s -b $P $U/orders/$OC | grep -q 'saved and confirmed'"
code=$(post --data-urlencode "id=$OD" "${O[@]}" $(ol 24) --data-urlencode "confirm=1" "$U/orders/save")
check "a draft is confirmed from its edit form ($code)" "[ $code = 200 ] && [ \$(sql \"select status from app.sales_orders where id=$OD\") = confirmed ]"
code=$(post --data-urlencode "id=$OC" "${O[@]}" $(ol 60) --data-urlencode "confirm=1" "$U/orders/save")
check "a confirmed order saved again stays confirmed, with no second confirmation logged ($code)" "[ $code = 200 ] && [ \$(sql \"select status from app.sales_orders where id=$OC\") = confirmed ] && [ \$(sql \"select count(*) from app.activity_log where entity_type='sales_order' and entity_id=$OC and action='order_confirmed'\") = 1 ]"
NO=$(sql "select count(*) from app.sales_orders")
code=$(post "${O[@]}" $(ol 12) --data-urlencode "fulfilled_outside=1" --data-urlencode "confirm=1" "$U/orders/save"); OH=$(sql "select max(id) from app.sales_orders")
check "an order recorded as history is saved closed, not confirmed ($code)" "[ $code = 200 ] && [ \$(sql \"select status from app.sales_orders where id=$OH\") = closed ] && [ \$(sql \"select count(*) from app.activity_log where entity_type='sales_order' and entity_id=$OH and action='order_confirmed'\") = 0 ]"
NO=$(sql "select count(*) from app.sales_orders")
code=$(post "${O[@]}" --data-urlencode "confirm=1" "$U/orders/save")
check "no lines: refused, nothing saved ($code)" "[ $code = 422 ] && [ \$(sql \"select count(*) from app.sales_orders\") = $NO ]"
as viewer
code=$(post "${O[@]}" $(ol 12) --data-urlencode "confirm=1" "$U/orders/save")
check "a viewer cannot save or confirm an order ($code)" "[ $code = 403 ] && [ \$(sql \"select count(*) from app.sales_orders\") = $NO ]"

echo "== press runs"
as processing
curl -s -b $P "$U/press-runs/new" > $T/form.html
check "the press run form offers Save and Post beside Save as Draft" "grep -q 'id=\"press-run-form-post-btn\"' $T/form.html && grep -q 'name=\"post\" value=\"1\"' $T/form.html && grep -q 'Save as Draft' $T/form.html"
code=$(post --data-urlencode "premises_id=1" --data-urlencode "run_on=2026-12-16" --data-urlencode "post=1" "$U/press-runs/save")
check "a press run with no fruit is refused, nothing saved ($code)" "[ $code = 422 ] && [ \$(sql 'select count(*) from app.press_runs') = 0 ] && grep -q 'Add at least one fruit lot' $T/out.html"
FL=$(sql "select id from app.lots where lot_number='L-OS-FRUIT'"); J=$(sql "select id from app.items where item_class='juice' order by id limit 1"); V=$(sql "select id from app.vessels where active order by id limit 1")
PR=(--data-urlencode "premises_id=1" --data-urlencode "run_on=2026-12-16" --data-urlencode "inputs[n1][lot_id]=$FL" --data-urlencode "outputs[n1][kind]=juice" --data-urlencode "outputs[n1][item_id]=$J" --data-urlencode "outputs[n1][qty]=30" --data-urlencode "outputs[n1][brix]=12" --data-urlencode "outputs[n1][vessel_id]=$V")
FB0=$(sql "select sum(qty_on_hand) from app.inventory_balances where lot_id=$FL"); LOTS0=$(sql "select count(*) from app.lots")
code=$(post "${PR[@]}" --data-urlencode "inputs[n1][qty_lb]=500" --data-urlencode "post=1" "$U/press-runs/save"); R=$(sql "select max(id) from app.press_runs")
check "Save and Post posts a press run in one step: fruit consumed, a juice lot created ($code)" "[ $code = 200 ] && [ \$(sql \"select status from app.press_runs where id=$R\") = posted ] && [ \$(sql \"select (sum(qty_on_hand) < $FB0) from app.inventory_balances where lot_id=$FL\") = t ] && [ \$(sql \"select count(*) from app.lots\") -gt $LOTS0 ]"
check "created and posted are both logged, in order" "[ \"\$(sql \"select string_agg(action, ',' order by id) from app.activity_log where entity_type='press_run' and entity_id=$R and action in ('press_run_created','press_run_posted')\")\" = 'press_run_created,press_run_posted' ]"
NP=$(sql "select count(*) from app.press_runs")
code=$(post "${PR[@]}" --data-urlencode "inputs[n1][qty_lb]=99999999" --data-urlencode "post=1" "$U/press-runs/save")
check "more fruit than is on hand: refused, nothing saved ($code)" "[ $code = 422 ] && [ \$(sql 'select count(*) from app.press_runs') = $NP ]"

echo "== packaging runs (the button and a refused save only)"
as packaging
curl -s -b $P "$U/packaging-runs/new" > $T/form.html
check "the packaging run form offers Save and Post beside Save as Draft" "grep -q 'id=\"packaging-run-form-post-btn\"' $T/form.html && grep -q 'name=\"post\" value=\"1\"' $T/form.html && grep -q 'Save as Draft' $T/form.html"
code=$(post --data-urlencode "post=1" "$U/packaging-runs/save")
check "a packaging run with nothing chosen is refused, nothing saved ($code)" "[ $code = 422 ] && [ \$(sql 'select count(*) from app.packaging_runs') = 0 ]"
echo "passed $pass, failed $fail"
