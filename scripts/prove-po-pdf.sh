#!/usr/bin/env bash
# Proves the purchase order document under php -S on a scratch database: the PDF downloaded from the order page says
# what the order says (item details, supplier notes, shipping, total, revision); Email to Supplier sends it as an
# attachment and records the send; a draft is stamped and is not emailed. Mail is NOT sent: the scratch config/.env
# must have no MALUMAIL_API_KEY (the script refuses otherwise), so each message is written to the PHP log instead.
set -u
cd "$(dirname "$0")/.."
PORT=$(grep -E '^APP_INTERNAL_PORT=' config/.env | cut -d= -f2); DB=$(grep -E '^DB_NAME=' config/.env | cut -d= -f2)
case "$DB" in *_dev|*_prove*) ;; *) echo "refusing to run against $DB: a proof writes — only a *_dev or *_prove* database" >&2; exit 2;; esac
if grep -qE '^MALUMAIL_API_KEY=.+' config/.env; then echo "refusing to run with a MaluMail key in config/.env: this proof must not send real mail" >&2; exit 2; fi
if ss -ltn | grep -q ":$PORT "; then echo "port $PORT is in use" >&2; exit 2; fi
PGPW=$(grep -E '^DB_PASSWORD=' config/.env | cut -d= -f2-); PGU=$(grep -E '^DB_USER=' config/.env | cut -d= -f2-)
pass=0; fail=0
check(){ if eval "$2"; then pass=$((pass+1)); echo "ok   $1"; else fail=$((fail+1)); echo "FAIL $1"; fi; }
sql() { PGPASSWORD=$PGPW psql -h 127.0.0.1 -U "$PGU" -d "$DB" -At -c "$1"; }
T=$(mktemp -d)
HASH=$(php -r "echo password_hash('owner-dev-password', PASSWORD_BCRYPT, ['cost' => 10]);")
sql "INSERT INTO app.users (email, display_name, password_hash, role, roles, status, email_verified_at)
     SELECT 'd-' || k || '@cidery.test', 'Doc ' || k, '$HASH', k, ARRAY[k], 'active', now() FROM unnest(ARRAY['purchasing','receiving']) k
     ON CONFLICT ((lower(email))) DO UPDATE SET password_hash = EXCLUDED.password_hash, roles = EXCLUDED.roles, status='active'" >/dev/null
php -S 127.0.0.1:$PORT -t html html/_router.php >$T/php.log 2>&1 & PHP_PID=$!
trap 'kill $PHP_PID 2>/dev/null; rm -rf $T' EXIT
sleep 1.5; U="http://127.0.0.1:$PORT"
login() { local jar=$T/jar-$1; local t; t=$(curl -s -b $jar -c $jar $U/login | grep -o 'name="csrf_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
  curl -s -o /dev/null -b $jar -c $jar -X POST --data-urlencode "csrf_token=$t" --data-urlencode "email=d-$1@cidery.test" --data-urlencode "password=owner-dev-password" $U/login; }
login purchasing; login receiving
P=$T/jar-purchasing
CSRF=$(curl -s -b $P "$U/settings/profile" | grep -o 'name="csrf_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
post() { curl -s -o $T/out.html -D $T/hdr -w '%{http_code}' -b $P -H 'HX-Request: true' -X POST --data-urlencode "csrf_token=$CSRF" "$@"; }

# Item 36 with details, bought from a supplier with an address on file and notes for the item.
SUP=$(sql "select id from app.suppliers where active order by id limit 1")
sql "update app.suppliers set email='orders@supplier.test' where id=$SUP; update app.items set purchase_description='Natural flavor, food grade', manufacturer='Givaudan' where id=36;
     delete from app.item_details where item_id=36; insert into app.item_details (item_id, position, name, value) values (36, 1, 'Carrier', 'Propylene glycol');
     insert into app.supplier_items (supplier_id, item_id, supplier_sku, purchase_unit_code, to_base_factor, po_notes) values ($SUP, 36, 'SKU-778', 'mL', 0.001, 'Ship in 1 L amber bottles')
     on conflict (supplier_id, item_id) do update set supplier_sku='SKU-778', po_notes='Ship in 1 L amber bottles', active=true" >/dev/null
L=(--data-urlencode "supplier_id=$SUP" --data-urlencode "premises_id=1" --data-urlencode "ordered_on=2026-12-20" --data-urlencode "shipping_cost=45" --data-urlencode "notes=Call before delivery"
   --data-urlencode "lines[n1][item_id]=36" --data-urlencode "lines[n1][qty_ordered]=2000" --data-urlencode "lines[n1][purchase_unit_code]=mL" --data-urlencode "lines[n1][unit_price]=0.5")
code=$(post "${L[@]}" "$U/purchase-orders/save"); PO=$(sql "select max(id) from app.purchase_orders"); NUM=$(sql "select number from app.purchase_orders where id=$PO")
pdf() { curl -s -o $T/$1.pdf -D $T/$1.hdr -w '%{http_code}' -b ${2:-$P} "$U/purchase-orders/$PO/pdf"; pdftotext -layout $T/$1.pdf $T/$1.txt 2>/dev/null; }
code=$(pdf draft)
check "a draft downloads as a PDF named for the order ($code)" "[ $code = 200 ] && head -c 5 $T/draft.pdf | grep -q '%PDF-' && grep -qi 'content-type: application/pdf' $T/draft.hdr && grep -qi \"content-disposition: attachment; filename=\\\"$NUM.pdf\\\"\" $T/draft.hdr"
check "it is stamped as a draft" "grep -q 'DRAFT' $T/draft.txt"
curl -s -b $P "$U/purchase-orders/$PO" > $T/view.html
check "a draft's page offers the PDF but not Email to Supplier" "grep -q 'id=\"purchase-order-view-pdf-btn\"' $T/view.html && ! grep -q 'id=\"purchase-order-view-email-btn\"' $T/view.html"
code=$(post --data-urlencode "to=orders@supplier.test" "$U/purchase-orders/$PO/email")
check "a draft is not emailed" "[ \$(sql \"select count(*) from app.purchase_order_sends where purchase_order_id=$PO\") = 0 ] && ! grep -q 'mail:dev' $T/php.log"
post "$U/purchase-orders/$PO/approve" >/dev/null
code=$(pdf open)
check "the approved order's PDF carries no stamp ($code)" "[ $code = 200 ] && ! grep -q 'DRAFT' $T/open.txt && grep -q \"$NUM\" $T/open.txt && grep -q 'PURCHASE ORDER' $T/open.txt"
check "it names the supplier, the item, our code and their SKU" "grep -q \"\$(sql \"select name from app.suppliers where id=$SUP\")\" $T/open.txt && grep -q \"\$(sql \"select name from app.items where id=36\")\" $T/open.txt && grep -q \"Our item \$(sql \"select code from app.items where id=36\")\" $T/open.txt && grep -q 'Your SKU SKU-778' $T/open.txt"
check "it says the item's description and details, and the supplier's notes" "grep -q 'Natural flavor, food grade' $T/open.txt && grep -q 'Manufacturer: Givaudan' $T/open.txt && grep -q 'Carrier: Propylene' $T/open.txt && grep -q 'Ship in 1 L amber bottles' $T/open.txt"
check "quantity, price, shipping, total and the order's notes are on it" "grep -q '2,000 mL' $T/open.txt && grep -q '\\\$0.50' $T/open.txt && grep -q '\\\$45.00' $T/open.txt && grep -q '\\\$1,045.00' $T/open.txt && grep -q 'Call before delivery' $T/open.txt"
curl -s -b $P "$U/purchase-orders/$PO" > $T/view.html
check "the approved order's page has both buttons, the supplier's address filled in" "grep -q 'id=\"purchase-order-view-pdf-btn\"' $T/view.html && grep -q 'id=\"purchase-order-view-email-btn\"' $T/view.html && grep -q 'name=\"to\"[^>]*value=\"orders@supplier.test\"' $T/view.html"
code=$(post --data-urlencode "to=not-an-address" "$U/purchase-orders/$PO/email")
check "a bad address is refused and nothing is sent" "[ \$(sql \"select count(*) from app.purchase_order_sends where purchase_order_id=$PO\") = 0 ] && ! grep -q 'mail:dev' $T/php.log"
code=$(post --data-urlencode "to=orders@supplier.test" --data-urlencode "cc=buyer@cidery.test" --data-urlencode "message=Please confirm the ship date." "$U/purchase-orders/$PO/email")
check "Email to Supplier sends the PDF to the supplier and a copy ($code)" "[ $code = 200 ] && grep -q \"mail:dev. to=orders@supplier.test subject=Purchase order $NUM from .* attachment=$NUM.pdf ([0-9]* bytes)\" $T/php.log && grep -q 'mail:dev. to=buyer@cidery.test' $T/php.log && grep -q 'Please confirm the ship date.' $T/php.log"
check "the send is recorded: to, copy, who, revision 0" "[ \"\$(sql \"select s.sent_to || '|' || s.cc || '|' || u.display_name || '|' || s.revision from app.purchase_order_sends s join app.users u on u.id = s.sent_by where s.purchase_order_id=$PO\")\" = 'orders@supplier.test|buyer@cidery.test|Doc purchasing|0' ] && [ \$(sql \"select count(*) from app.activity_log where entity_type='purchase_order' and entity_id=$PO and action='po_emailed'\") = 1 ]"
curl -s -b $P "$U/purchase-orders/$PO" > $T/view.html
check "the order page says when and to whom it was emailed" "grep -q 'id=\"purchase-order-view-last-sent\"' $T/view.html && grep -q 'Emailed to orders@supplier.test (copy to buyer@cidery.test)' $T/view.html && ! grep -q 'purchase-order-view-sent-stale' $T/view.html"
# Changed after approval: the PDF is the new revision and the page says the supplier has the old one.
L1=$(sql "select id from app.purchase_order_lines where purchase_order_id=$PO")
code=$(post --data-urlencode "id=$PO" --data-urlencode "ordered_on=2026-12-20" --data-urlencode "shipping_cost=45" --data-urlencode "notes=Call before delivery" --data-urlencode "lines[n1][id]=$L1" --data-urlencode "lines[n1][item_id]=36" --data-urlencode "lines[n1][qty_ordered]=3000" --data-urlencode "lines[n1][purchase_unit_code]=mL" --data-urlencode "lines[n1][unit_price]=0.5" "$U/purchase-orders/save")
code2=$(pdf rev)
check "after a change the PDF is revision 1, named for it, with the new quantity ($code, $code2)" "[ $code = 200 ] && [ $code2 = 200 ] && grep -q 'Revision 1' $T/rev.txt && grep -q '3,000 mL' $T/rev.txt && grep -qi \"filename=\\\"$NUM-rev1.pdf\\\"\" $T/rev.hdr"
curl -s -b $P "$U/purchase-orders/$PO" > $T/view.html
check "the page warns that the supplier has not been sent revision 1" "grep -q 'id=\"purchase-order-view-sent-stale\"' $T/view.html"
code=$(post --data-urlencode "to=orders@supplier.test" "$U/purchase-orders/$PO/email")
check "sending again records revision 1 and clears the warning ($code)" "[ \"\$(sql \"select string_agg(revision::text, ',' order by id) from app.purchase_order_sends where purchase_order_id=$PO\")\" = '0,1' ] && grep -q \"subject=Purchase order $NUM (revision 1)\" $T/php.log && ! curl -s -b $P \"$U/purchase-orders/$PO\" | grep -q 'purchase-order-view-sent-stale'"
# Receiving alone reads purchasing? It may download only if it can read orders; it can never email.
R=$T/jar-receiving; RC=$(curl -s -b $R "$U/settings/profile" | grep -o 'name="csrf_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
code=$(curl -s -o /dev/null -w '%{http_code}' -b $R -H 'HX-Request: true' -X POST --data-urlencode "csrf_token=$RC" --data-urlencode "to=orders@supplier.test" "$U/purchase-orders/$PO/email")
check "a role without purchasing.write cannot email an order ($code)" "[ $code = 403 ] && [ \$(sql \"select count(*) from app.purchase_order_sends where purchase_order_id=$PO\") = 2 ]"
code=$(curl -s -o /dev/null -w '%{http_code}' "$U/purchase-orders/$PO/pdf")
check "signed out, there is no PDF ($code)" "[ $code != 200 ]"
# The letterhead: the company's address and logo from Setup, Organization (db/044).
sql "INSERT INTO app.users (email, display_name, password_hash, role, roles, status, email_verified_at) VALUES ('d-admin@cidery.test', 'Doc admin', '$HASH', 'admin', ARRAY['admin'], 'active', now())
     ON CONFLICT ((lower(email))) DO UPDATE SET password_hash = EXCLUDED.password_hash, roles = EXCLUDED.roles, status='active'" >/dev/null
login admin; A=$T/jar-admin; AC=$(curl -s -b $A "$U/settings/profile" | grep -o 'name="csrf_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
php -r '$i = imagecreatetruecolor(240, 80); imagefill($i, 0, 0, imagecolorallocate($i, 20, 90, 60)); imagepng($i, $argv[1]);' $T/logo.png; echo "not an image" > $T/logo.txt
S0=(-F "csrf_token=$AC" -F "client_name=Orchard Lane Cidery" -F "timezone=America/New_York" -F "volume_display_unit=$(sql "select volume_display_unit from app.client_settings")" -F "mass_display_unit=$(sql "select mass_display_unit from app.client_settings")" -F "fruit_display_unit=$(sql "select fruit_display_unit from app.client_settings")")
curl -s -b $A "$U/settings/client" > $T/set.html
check "Setup, Organization asks for the company's address, phone, email and logo" "grep -q 'name=\"address\"' $T/set.html && grep -q 'name=\"phone\"' $T/set.html && grep -q 'type=\"file\"[^>]*name=\"logo\"' $T/set.html && grep -q 'multipart/form-data' $T/set.html"
code=$(curl -s -o $T/out.html -w '%{http_code}' -b $A -H 'HX-Request: true' "${S0[@]}" --form-string "address=41 Orchard Lane
Hudson, NY 12534" -F "phone=518-555-0100" -F "email=orders@orchardlane.test" -F "logo=@$T/logo.txt;type=image/png" "$U/settings/client/save")
check "a file that is not an image is refused as a logo ($code)" "[ $code = 422 ] && grep -q 'PNG or JPG' $T/out.html && [ \$(sql 'select count(*) from app.client_logo') = 0 ]"
code=$(curl -s -o $T/out.html -w '%{http_code}' -b $A -H 'HX-Request: true' "${S0[@]}" --form-string "address=41 Orchard Lane
Hudson, NY 12534" -F "phone=518-555-0100" -F "email=orders@orchardlane.test" -F "logo=@$T/logo.png;type=image/png" "$U/settings/client/save")
check "the address and a PNG logo are saved ($code)" "[ $code = 200 ] && [ \"\$(sql \"select phone || '|' || email || '|' || (address like '41 Orchard Lane%Hudson, NY 12534') from app.client_settings\")\" = '518-555-0100|orders@orchardlane.test|true' ] && [ \"\$(sql \"select mime_type || '|' || length(data) from app.client_logo\")\" = \"image/png|\$(stat -c %s $T/logo.png)\" ]"
code=$(curl -s -o $T/logo.out -D $T/logo.hdr -w '%{http_code}' -b $A "$U/settings/client/logo")
check "the logo is served back for the preview, and only to an administrator ($code)" "[ $code = 200 ] && cmp -s $T/logo.out $T/logo.png && grep -qi 'content-type: image/png' $T/logo.hdr && [ \$(curl -s -o /dev/null -w '%{http_code}' -b $P $U/settings/client/logo) = 403 ]"
code=$(pdf head)
check "the PDF carries the company name, address, phone and email ($code)" "[ $code = 200 ] && grep -q 'Orchard Lane Cidery' $T/head.txt && grep -q '41 Orchard Lane' $T/head.txt && grep -q 'Hudson, NY 12534' $T/head.txt && grep -q '518-555-0100 · orders@orchardlane.test' $T/head.txt"
check "the PDF has the logo in it" "[ \$(pdfimages -list $T/head.pdf | grep -c ' image ') -ge 1 ] && [ \$(pdfimages -list $T/open.pdf | grep -c ' image ') = 0 ]"
code=$(curl -s -o $T/out.html -w '%{http_code}' -b $A -H 'HX-Request: true' "${S0[@]}" --form-string "address=41 Orchard Lane" -F "remove_logo=1" "$U/settings/client/save"); pdf nologo >/dev/null
check "the logo can be removed; the PDF then has none ($code)" "[ $code = 200 ] && [ \$(sql 'select count(*) from app.client_logo') = 0 ] && [ \$(pdfimages -list $T/nologo.pdf | grep -c ' image ') = 0 ] && grep -q '41 Orchard Lane' $T/nologo.txt"
check "no PHP errors were logged" "! grep -iE 'warning|fatal|notice|deprecated' $T/php.log | grep -vq 'mail:dev'"
[ $fail = 0 ] || grep -iE 'warning|fatal|notice' $T/php.log | head -5
echo "passed $pass, failed $fail"
