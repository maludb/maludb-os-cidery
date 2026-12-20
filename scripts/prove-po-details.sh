#!/usr/bin/env bash
# Proves db/040 under php -S on a scratch database: an item's purchase description, manufacturer and named details
# set once on the item; a supplier's own notes for the item; both copied onto purchase order lines (and kept there
# when the item later changes); shipping on the order and in its total; the refusals.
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
     VALUES ('p-purchasing@cidery.test', 'PO purchasing', '$HASH', 'purchasing', ARRAY['purchasing'], 'active', now())
     ON CONFLICT ((lower(email))) DO UPDATE SET password_hash = EXCLUDED.password_hash, roles = EXCLUDED.roles, status='active'" >/dev/null
php -S 127.0.0.1:$PORT -t html html/_router.php >$T/php.log 2>&1 & PHP_PID=$!
trap 'kill $PHP_PID 2>/dev/null; rm -rf $T' EXIT
sleep 1.5; U="http://127.0.0.1:$PORT"; P=$T/jar
t=$(curl -s -b $P -c $P $U/login | grep -o 'name="csrf_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
curl -s -o /dev/null -b $P -c $P -X POST --data-urlencode "csrf_token=$t" --data-urlencode "email=p-purchasing@cidery.test" --data-urlencode "password=owner-dev-password" $U/login
CSRF=$(curl -s -b $P "$U/settings/profile" | grep -o 'name="csrf_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
post() { curl -s -o $T/out.html -D $T/hdr -w '%{http_code}' -b $P -H 'HX-Request: true' -X POST --data-urlencode "csrf_token=$CSRF" "$@"; }

# An item two suppliers sell: its supplier-item rows SI (supplier S) and the other supplier S2.
read -r I S SI S2 < <(sql "select a.item_id, a.supplier_id, a.id, b.supplier_id from app.supplier_items a join app.supplier_items b on b.item_id = a.item_id and b.supplier_id <> a.supplier_id
  join app.items i on i.id = a.item_id join app.item_classes c on c.code = i.item_class where a.active and b.active and i.active and c.purchasable order by a.id limit 1" | tr '|' ' ')
[ -n "${I:-}" ] || { echo "no item with two suppliers in $DB" >&2; exit 2; }
UNIT=$(sql "select base_unit_code from app.items where id=$I")
ITEM=(--data-urlencode "id=$I")
while IFS='|' read -r k v; do ITEM+=(--data-urlencode "$k=$v"); done < <(sql "select k || '|' || v from app.items i, lateral (values ('code', code), ('name', name), ('item_class', item_class), ('base_unit_code', base_unit_code),
  ('default_receipt_status', default_receipt_status), ('consumption_mode', consumption_mode), ('costing_method', costing_method), ('ttb_material_category', ttb_material_category),
  ('active', '1'), ('lot_controlled', case when lot_controlled then '1' else '' end)) x(k, v) where i.id=$I")

curl -s -b $P "$U/items/$I/edit" > $T/form.html
check "the item form has a Purchase details tab with description, manufacturer and detail rows" "grep -q 'id=\"item-form-tab-details\"' $T/form.html && grep -q 'name=\"purchase_description\"' $T/form.html && grep -q 'name=\"manufacturer\"' $T/form.html && grep -q 'id=\"item-form-add-detail-btn\"' $T/form.html && grep -q 'details\[__N__\]\[name\]' $T/form.html"
code=$(post "${ITEM[@]}" --data-urlencode "purchase_description=12 oz sleek aluminum can, bright" --data-urlencode "manufacturer=Ball" --data-urlencode "manufacturer_part_no=B-12S" \
  --data-urlencode "details[a][name]=Liner" --data-urlencode "details[a][value]=BPA-NI" --data-urlencode "details[b][name]=End size" --data-urlencode "details[b][value]=202" \
  --data-urlencode "details[c][name]=" --data-urlencode "details[c][value]=" "$U/items/save")
check "the item saves its description, manufacturer and details; blank rows are dropped ($code)" "[ $code = 200 ] && [ \"\$(sql \"select purchase_description || '|' || manufacturer || '|' || manufacturer_part_no from app.items where id=$I\")\" = '12 oz sleek aluminum can, bright|Ball|B-12S' ] && [ \"\$(sql \"select string_agg(name || '=' || value, ',' order by position) from app.item_details where item_id=$I\")\" = 'Liner=BPA-NI,End size=202' ]"
curl -s -b $P "$U/items/$I" > $T/view.html
check "the item page shows them" "grep -q 'id=\"item-view-detail-manufacturer\"' $T/view.html && grep -q 'BPA-NI' $T/view.html && grep -q '12 oz sleek aluminum can, bright' $T/view.html"
curl -s -b $P "$U/items/$I/edit" > $T/form.html
check "the edit form shows the saved rows and suggests the names in use" "grep -q 'value=\"BPA-NI\"' $T/form.html && grep -q '<option value=\"End size\">' $T/form.html"
code=$(post "${ITEM[@]}" --data-urlencode "details[a][name]=Liner" --data-urlencode "details[a][value]=Epoxy" --data-urlencode "details[b][name]=liner" --data-urlencode "details[b][value]=BPA-NI" "$U/items/save")
check "a detail listed twice is refused and nothing changes ($code)" "[ $code = 422 ] && grep -q 'listed twice' $T/out.html && [ \$(sql \"select count(*) from app.item_details where item_id=$I\") = 2 ] && [ \"\$(sql \"select manufacturer from app.items where id=$I\")\" = Ball ]"
code=$(post "${ITEM[@]}" --data-urlencode "details[a][name]=Liner" --data-urlencode "details[a][value]=" "$U/items/save")
check "a detail with no value is refused ($code)" "[ $code = 422 ] && grep -q 'both a name and a value' $T/out.html"

SIU=$(sql "select purchase_unit_code from app.supplier_items where id=$SI")
code=$(post --data-urlencode "supplier_item_id=$SI" --data-urlencode "purchase_unit_code=$SIU" --data-urlencode "po_notes=Ship on half-height pallets" "$U/items/$I/suppliers/save")
check "the item's Suppliers tab saves notes for one supplier ($code)" "[ $code = 200 ] && [ \"\$(sql \"select po_notes from app.supplier_items where id=$SI\")\" = 'Ship on half-height pallets' ] && grep -q 'Ship on half-height pallets' $T/out.html && [ -z \"\$(sql \"select po_notes from app.supplier_items where item_id=$I and supplier_id=$S2\")\" ]"
curl -s -b $P "$U/suppliers/$S/items/edit?supplier_item_id=$SI" > $T/sup.html
check "the supplier's Items form carries the same notes" "grep -q 'name=\"po_notes\"' $T/sup.html && grep -q 'Ship on half-height pallets' $T/sup.html"

curl -s -b $P -G --data-urlencode "n=n1" --data-urlencode "supplier_id=$S" --data-urlencode "lines[n1][item_id]=$I" "$U/purchase-orders/line-row" > $T/line.html
check "choosing the item on an order shows its description, details and the supplier's notes" "grep -q '12 oz sleek aluminum can, bright' $T/line.html && grep -q 'Manufacturer: Ball · Part no.: B-12S · Liner: BPA-NI · End size: 202' $T/line.html && grep -q 'Ship on half-height pallets' $T/line.html"
curl -s -b $P -G --data-urlencode "n=n1" --data-urlencode "supplier_id=$S2" --data-urlencode "lines[n1][item_id]=$I" "$U/purchase-orders/line-row" > $T/line2.html
check "another supplier's order shows the item's details but not those notes" "grep -q 'Liner: BPA-NI' $T/line2.html && ! grep -q 'half-height' $T/line2.html"
curl -s -b $P "$U/purchase-orders/new" > $T/po.html
check "the order form asks for the shipping cost" "grep -q 'name=\"shipping_cost\"' $T/po.html"

L=(--data-urlencode "premises_id=1" --data-urlencode "lines[n1][item_id]=$I" --data-urlencode "lines[n1][qty_ordered]=1000" --data-urlencode "lines[n1][purchase_unit_code]=$UNIT" --data-urlencode "lines[n1][unit_price]=0.5")
N0=$(sql "select count(*) from app.purchase_orders")
code=$(post "${L[@]}" --data-urlencode "supplier_id=$S" --data-urlencode "shipping_cost=-5" "$U/purchase-orders/save")
check "negative shipping is refused ($code)" "[ $code = 422 ] && grep -q 'Shipping must be' $T/out.html && [ \$(sql \"select count(*) from app.purchase_orders\") = $N0 ]"
code=$(post "${L[@]}" --data-urlencode "supplier_id=$S" --data-urlencode "shipping_cost=125.50" --data-urlencode "approve=1" "$U/purchase-orders/save"); A=$(sql "select max(id) from app.purchase_orders")
WANT=$'12 oz sleek aluminum can, bright\nManufacturer: Ball · Part no.: B-12S · Liner: BPA-NI · End size: 202'
check "the order keeps its shipping cost ($code)" "[ $code = 200 ] && [ \$(sql \"select shipping_cost from app.purchase_orders where id=$A\") = 125.50 ]"
check "its line carries the item's description and details, and the supplier's notes" "[ \"\$(sql \"select item_details from app.purchase_order_lines where purchase_order_id=$A\")\" = \"\$WANT\" ] && [ \"\$(sql \"select supplier_notes from app.purchase_order_lines where purchase_order_id=$A\")\" = 'Ship on half-height pallets' ]"
curl -s -b $P "$U/purchase-orders/$A" > $T/pov.html
check "the order page shows them, the shipping and the total (500.00 + 125.50)" "grep -q 'Liner: BPA-NI' $T/pov.html && grep -q 'Ship on half-height pallets' $T/pov.html && grep -q 'id=\"purchase-order-view-totals-shipping\">\\\$125.50' $T/pov.html && grep -q 'id=\"purchase-order-view-totals-total\">\\\$625.50' $T/pov.html"
code=$(post "${L[@]}" --data-urlencode "supplier_id=$S2" "$U/purchase-orders/save"); D=$(sql "select max(id) from app.purchase_orders")
check "the other supplier's order: details, no notes, no shipping ($code)" "[ $code = 200 ] && [ $D != $A ] && [ \"\$(sql \"select (item_details like '%End size: 202') || '|' || (supplier_notes is null) || '|' || po.shipping_cost from app.purchase_order_lines l join app.purchase_orders po on po.id = l.purchase_order_id where po.id=$D\")\" = 'true|true|0.00' ]"

code=$(post "${ITEM[@]}" --data-urlencode "manufacturer=Crown" --data-urlencode "details[a][name]=Liner" --data-urlencode "details[a][value]=Epoxy" "$U/items/save")
check "the item is changed afterwards ($code)" "[ $code = 200 ] && [ \"\$(sql \"select string_agg(name || '=' || value, ',') from app.item_details where item_id=$I\")\" = 'Liner=Epoxy' ]"
check "the approved order still says what was ordered" "[ \"\$(sql \"select item_details from app.purchase_order_lines where purchase_order_id=$A\")\" = \"\$WANT\" ]"
code=$(post --data-urlencode "id=$D" "${L[@]}" --data-urlencode "supplier_id=$S2" --data-urlencode "shipping_cost=40" "$U/purchase-orders/save")
check "saving the draft again takes the item's new details and the shipping ($code)" "[ $code = 200 ] && [ \"\$(sql \"select item_details || '|' || po.shipping_cost from app.purchase_order_lines l join app.purchase_orders po on po.id = l.purchase_order_id where po.id=$D\")\" = 'Manufacturer: Crown · Liner: Epoxy|40.00' ]"
curl -s -b $P "$U/purchase-orders/$D/edit" > $T/poe.html
check "the draft's edit form shows the shipping cost" "grep -q 'name=\"shipping_cost\" value=\"40.00\"' $T/poe.html || grep -q 'value=\"40.00\"[^>]*name=\"shipping_cost\"' $T/poe.html"
check "no PHP errors were logged" "! grep -qiE 'warning|fatal|notice|deprecated' $T/php.log"
[ $fail = 0 ] || grep -iE 'warning|fatal|notice' $T/php.log | head -5
echo "passed $pass, failed $fail"
