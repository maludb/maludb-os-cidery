#!/usr/bin/env bash
# Proves the accounting outbox (db/038, docs/23-accounting-outbox.md) under php -S on a scratch database: the events the
# migration wrote for the suppliers and customers already there; a supplier and a customer saved, changed, deactivated
# and deleted through the screens; a receipt posted (one balanced journal, in the posting's transaction, none for a
# draft); the events being immutable; the API (the token, reading in order, delivered / failed / requeue / skip and
# their refusals); the backfill of the receipts posted before the outbox.
# Reads DB_NAME and APP_INTERNAL_PORT from config/.env (a scratch checkout's — it refuses the live database).
# The receipt's lines are items 36 and 38 by the mL, as on the copy of the live data this was written against.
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
php -S 127.0.0.1:$PORT -t html html/_router.php >$T/php.log 2>&1 & PHP_PID=$!
trap 'kill $PHP_PID 2>/dev/null; rm -rf $T' EXIT
sleep 1.5; U="http://127.0.0.1:$PORT"; P=$T/jar
t=$(curl -s -b $P -c $P $U/login | grep -o 'name="csrf_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
curl -s -o /dev/null -b $P -c $P -X POST --data-urlencode "csrf_token=$t" --data-urlencode "email=a-admin@cidery.test" --data-urlencode "password=owner-dev-password" $U/login
CSRF=$(curl -s -b $P "$U/settings/profile" | grep -o 'name="csrf_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
post() { curl -s -o $T/out.html -D $T/hdr -w '%{http_code}' -b $P -H 'HX-Request: true' -X POST --data-urlencode "csrf_token=$CSRF" "$@"; }
ev() { sql "select count(*) from app.accounting_events where $1"; }
last() { sql "select $1 from app.accounting_events where source_type='$2' and source_id=$3 and kind in ('party', 'journal') order by id desc limit 1"; }   # a receipt's draft bill is scripts/prove-accounting-documents.sh's

echo "== what the migration wrote"
check "every supplier and customer already there has one event" "[ \$(sql \"select count(*) from app.suppliers s where (select count(*) from app.accounting_events e where e.source_type='supplier' and e.source_id=s.id) <> 1\") = 0 ] && [ \$(sql \"select count(*) from app.customers c where (select count(*) from app.accounting_events e where e.source_type='customer' and e.source_id=c.id) <> 1\") = 0 ]"
check "every event has its delivery row, pending" "[ \$(sql \"select count(*) from app.accounting_events e left join app.accounting_event_deliveries d on d.event_id=e.id where d.status is distinct from 'pending'\") = 0 ]"
check "the item classes are sorted into their inventories" "[ \"\$(sql \"select string_agg(code || '=' || inventory_role, ',' order by code) from app.item_classes where code in ('fruit','juice','packaging','finished_good','cl')\")\" = 'cl=inventory_packaging,finished_good=inventory_finished_goods,fruit=inventory_raw_materials,juice=inventory_juice,packaging=inventory_packaging' ]"

echo "== a supplier through the screens"
N0=$(ev "true")
code=$(post --data-urlencode "name=SMOKE Outbox Orchard" --data-urlencode "kind=orchard" --data-urlencode "email=farm@smoke.invalid" --data-urlencode "address=4 Orchard Lane" --data-urlencode "active=1" $U/suppliers/save)
SID=$(sql "select id from app.suppliers where name='SMOKE Outbox Orchard'")
check "saved ($code): one event, supplier:$SID:v1" "[ -n \"$SID\" ] && [ \$(ev \"true\") = $((N0+1)) ] && [ \"\$(last event_key supplier $SID)\" = supplier:$SID:v1 ]"
check "the event names the party as every ledger will know it" "[ \"\$(last \"payload->'party'->>'ref' || '|' || (payload->'party'->>'ledger_record') || '|' || (payload->'party'->>'name') || '|' || (payload->'party'->>'email') || '|' || (payload->'party'->>'active')\" supplier $SID)\" = 'supplier:$SID|vendor|SMOKE Outbox Orchard|farm@smoke.invalid|true' ]"
post --data-urlencode "id=$SID" --data-urlencode "name=SMOKE Outbox Orchard" --data-urlencode "kind=orchard" --data-urlencode "email=farm@smoke.invalid" --data-urlencode "address=4 Orchard Lane" --data-urlencode "notes=only a note changed" --data-urlencode "active=1" $U/suppliers/save >/dev/null
check "a change the ledger does not keep (notes) writes nothing" "[ \$(ev \"source_type='supplier' and source_id=$SID\") = 1 ]"
post --data-urlencode "id=$SID" --data-urlencode "name=SMOKE Outbox Orchard Co" --data-urlencode "kind=orchard" --data-urlencode "email=farm@smoke.invalid" --data-urlencode "address=4 Orchard Lane" --data-urlencode "active=1" $U/suppliers/save >/dev/null
check "a rename is a second event, v2, with the new name" "[ \"\$(last \"event_key || '|' || (payload->'party'->>'name')\" supplier $SID)\" = 'supplier:$SID:v2|SMOKE Outbox Orchard Co' ]"
post $U/suppliers/$SID/delete >/dev/null
check "deleted (no history): a last event says inactive and deleted" "[ \$(sql \"select count(*) from app.suppliers where id=$SID\") = 0 ] && [ \"\$(last \"event_key || '|' || (payload->'party'->>'active') || '|' || (payload->'party'->>'deleted')\" supplier $SID)\" = 'supplier:$SID:v3|false|true' ]"

echo "== a customer through the screens"
post --data-urlencode "name=SMOKE Outbox Tap Room" --data-urlencode "kind=retailer" --data-urlencode "default_destination=tax_paid_sale" --data-urlencode "address=9 High St" --data-urlencode "active=1" $U/customers/save >/dev/null
CID=$(sql "select id from app.customers where name='SMOKE Outbox Tap Room'")
check "saved: one event for the ledger's customer" "[ \"\$(last \"event_key || '|' || (payload->'party'->>'ledger_record') || '|' || (payload->'party'->>'address')\" customer $CID)\" = 'customer:$CID:v1|customer|9 High St' ]"

echo "== a receipt"
SUP=$(sql "select supplier_id from app.purchase_orders order by id desc limit 1")
curl -s -o /dev/null -b $P -H 'HX-Request: true' -X POST --data-urlencode "csrf_token=$CSRF" --data-urlencode "supplier_id=$SUP" --data-urlencode "premises_id=1" --data-urlencode "approve=1" \
  --data-urlencode "lines[n1][item_id]=36" --data-urlencode "lines[n1][qty_ordered]=1000" --data-urlencode "lines[n1][purchase_unit_code]=mL" --data-urlencode "lines[n1][unit_price]=0.5" \
  --data-urlencode "lines[n2][item_id]=38" --data-urlencode "lines[n2][qty_ordered]=1000" --data-urlencode "lines[n2][purchase_unit_code]=mL" --data-urlencode "lines[n2][unit_price]=0.5" "$U/purchase-orders/save"
PO=$(sql "select max(id) from app.purchase_orders where status='open'"); L1=$(sql "select id from app.purchase_order_lines where purchase_order_id=$PO and item_id=36"); L2=$(sql "select id from app.purchase_order_lines where purchase_order_id=$PO and item_id=38")
LOC=$(sql "select id from app.locations where premises_id=1 and active order by (kind='receiving') desc, id limit 1")
H=(--data-urlencode "purchase_order_id=$PO" --data-urlencode "premises_id=1" --data-urlencode "receiving_location_id=$LOC" --data-urlencode "received_at=2026-12-16T15:00")
line() { echo --data-urlencode "lines[$1][item_id]=$2" --data-urlencode "lines[$1][purchase_order_line_id]=$3" --data-urlencode "lines[$1][qty_received]=$4" --data-urlencode "lines[$1][purchase_unit_code]=mL" --data-urlencode "lines[$1][unit_price]=0.5"; }
J0=$(ev "kind='journal'")
code=$(post "${H[@]}" $(line n1 36 $L1 400) "$U/receipts/save"); D=$(sql "select max(id) from app.goods_receipts")
check "a draft receipt writes no journal ($code)" "[ \$(sql \"select status from app.goods_receipts where id=$D\") = draft ] && [ \$(ev \"kind='journal'\") = $J0 ]"
code=$(post "${H[@]}" $(line n1 36 $L1 250) $(line n2 38 $L2 1000) --data-urlencode "receive=1" "$U/receipts/save"); R=$(sql "select max(id) from app.goods_receipts")
NUM=$(sql "select number from app.goods_receipts where id=$R")
EXPECT=$(sql "select sum(round(qty_base*unit_cost_base,2)) from app.goods_receipt_lines where goods_receipt_id=$R")
check "a posted receipt writes one journal, goods_receipt:$R ($code)" "[ \$(sql \"select status from app.goods_receipts where id=$R\") = posted ] && [ \$(ev \"kind='journal'\") = $((J0+1)) ] && [ \"\$(last event_key goods_receipt $R)\" = goods_receipt:$R ]"
check "its amount is the receipt's quantity × cost ($EXPECT)" "[ \"\$(last amount goods_receipt $R)\" = \"$EXPECT\" ] && [ \"\$(last \"payload->>'total'\" goods_receipt $R)\" = \"$EXPECT\" ]"
check "debits = credits = the amount; one debit per line, one credit to goods received not invoiced" "[ \"\$(sql \"select sum((l->>'debit')::numeric) || '|' || sum((l->>'credit')::numeric) || '|' || count(*) filter (where (l->>'debit')::numeric > 0) || '|' || string_agg(l->>'role', ',') filter (where (l->>'credit')::numeric > 0) from app.accounting_events e, jsonb_array_elements(e.payload->'lines') l where e.event_key='goods_receipt:$R'\")\" = \"$EXPECT|$EXPECT|2|goods_received_not_invoiced\" ]"
check "each debit is the inventory its item class is kept in" "[ \$(sql \"select count(*) from app.accounting_events e, jsonb_array_elements(e.payload->'lines') l join app.items i on i.id = (l->'item'->>'id')::bigint join app.item_classes c on c.code = i.item_class where e.event_key='goods_receipt:$R' and l->>'role' = c.inventory_role\") = 2 ]"
check "it carries the document, the date, the supplier's ref, the order and the lots" "[ \"\$(last \"(payload->'document'->>'number') || '|' || (payload->>'date') || '|' || (payload->'party'->>'ref') || '|' || (payload->>'entry') || '|' || (payload->'lines'->0->'lot'->>'number' is not null)\" goods_receipt $R)\" = \"$NUM|2026-12-16|supplier:$SUP|receipt|true\" ] && [ \"\$(last \"payload->>'reference'\" goods_receipt $R)\" = \"\$(sql \"select number from app.purchase_orders where id=$PO\")\" ]"
check "the supplier's party event comes before the receipt's journal" "[ \$(sql \"select min(id) from app.accounting_events where source_type='supplier' and source_id=$SUP\") -lt \$(last id goods_receipt $R) ]"
code=$(post --data-urlencode "id=$D" "${H[@]}" $(line n1 36 $L1 400) --data-urlencode "receive=1" "$U/receipts/save")
check "the draft received from its edit form writes its own journal ($code)" "[ \"\$(last \"event_key || '|' || amount\" goods_receipt $D)\" = \"goods_receipt:$D|\$(sql \"select sum(round(qty_base*unit_cost_base,2)) from app.goods_receipt_lines where goods_receipt_id=$D\")\" ]"
J1=$(ev "kind='journal'")
check "writing it again changes nothing" "[ \"\$(php -r 'require \"app/bootstrap.php\"; \$p = db(); \$p->beginTransaction(); var_export(accounting_receipt_event(\$p, '$R')); \$p->commit();')\" = NULL ] && [ \$(ev \"kind='journal'\") = $J1 ]"

echo "== the events cannot be changed"
check "an update is refused" "sql \"update app.accounting_events set amount = 1 where event_key='goods_receipt:$R'\" | grep -q 'is immutable'"
check "a delete is refused" "sql \"delete from app.accounting_events where event_key='goods_receipt:$R'\" | grep -q 'is immutable'"
check "a journal that does not balance is refused" "sql \"insert into app.accounting_events (event_key, kind, source_type, source_id, occurred_on, amount, payload) values ('smoke:unbalanced', 'journal', 'smoke', 1, current_date, 10, '{\\\"lines\\\":[{\\\"role\\\":\\\"inventory_juice\\\",\\\"debit\\\":\\\"10.00\\\",\\\"credit\\\":\\\"0.00\\\"},{\\\"role\\\":\\\"goods_received_not_invoiced\\\",\\\"debit\\\":\\\"0.00\\\",\\\"credit\\\":\\\"9.00\\\"}]}')\" | grep -q 'does not balance'"
check "a journal naming an unknown role is refused" "sql \"insert into app.accounting_events (event_key, kind, source_type, source_id, occurred_on, amount, payload) values ('smoke:role', 'journal', 'smoke', 1, current_date, 10, '{\\\"lines\\\":[{\\\"role\\\":\\\"petty_cash\\\",\\\"debit\\\":\\\"10.00\\\",\\\"credit\\\":\\\"0.00\\\"},{\\\"role\\\":\\\"goods_received_not_invoiced\\\",\\\"debit\\\":\\\"0.00\\\",\\\"credit\\\":\\\"10.00\\\"}]}')\" | grep -q 'unknown role'"
check "an item class cannot be kept in a role that is not an inventory" "sql \"update app.item_classes set inventory_role = 'excise_tax' where code = 'fruit'\" | grep -q 'not an inventory role'"

echo "== the API"
A=$U/api/v1/accounting
api() { curl -s -o $T/api.json -w '%{http_code}' -H "Authorization: Bearer $TOKEN" "$@"; }
jq_() { php -r '$j = json_decode(file_get_contents($argv[1]), true); $v = $j; foreach (explode(".", $argv[2]) as $k) { $v = is_array($v) ? ($v[$k] ?? null) : null; } echo is_bool($v) ? ($v ? "true" : "false") : (is_array($v) ? count($v) : (string) $v);' $T/api.json "$1"; }
TOKEN=nothing
check "no token: 401" "[ \$(curl -s -o /dev/null -w '%{http_code}' $A/whoami) = 401 ] && [ \$(api $A/events) = 401 ]"
TOKEN=$(php scripts/accounting-token.php mint "SMOKE connector" | grep -o 'cidacct_[a-f0-9]*')
check "a minted token is kept only as its hash" "[ \${#TOKEN} = 56 ] && [ \$(sql \"select count(*) from app.accounting_tokens where token_hash = encode(sha256('$TOKEN'::bytea), 'hex') and label = 'SMOKE connector'\") = 1 ] && ! sql \"select * from app.accounting_tokens\" | grep -q \"$TOKEN\""
code=$(api $A/whoami)
check "whoami ($code): the client, the currency, the outbox's counts; no session cookie" "[ $code = 200 ] && [ \"\$(jq_ currency)\" = USD ] && [ \"\$(jq_ outbox.counts.pending)\" = \$(sql \"select count(*) from app.accounting_event_deliveries where status='pending'\") ] && ! curl -s -D - -o /dev/null -H \"Authorization: Bearer $TOKEN\" $A/whoami | grep -qi '^set-cookie'"
code=$(api $A/roles)
check "roles ($code): every role with its suggested account, the used ones marked, the item classes" "[ $code = 200 ] && [ \"\$(jq_ roles)\" = \$(sql 'select count(*) from app.accounting_roles') ] && [ \"\$(php -r '\$j = json_decode(file_get_contents(\$argv[1]), true); foreach (\$j[\"roles\"] as \$r) { if (\$r[\"role\"] === \"goods_received_not_invoiced\") { echo \$r[\"suggested_code\"], \"|\", var_export(\$r[\"used\"], true); } }' $T/api.json)\" = '2050|true' ] && [ \"\$(jq_ item_classes)\" = \$(sql 'select count(*) from app.item_classes') ]"
code=$(api "$A/events?status=pending&limit=3")
check "pending events come oldest first, three at a time, with the place to go on from ($code)" "[ $code = 200 ] && [ \"\$(jq_ events)\" = 3 ] && [ \"\$(jq_ events.0.id)\" = \$(sql 'select min(id) from app.accounting_events') ] && [ \"\$(jq_ next_after)\" = \"\$(jq_ events.2.id)\" ]"
code=$(api "$A/events?kind=journal")
check "kind=journal gives only journals ($code)" "[ \"\$(jq_ events)\" = \$(ev \"kind='journal'\") ] && [ \"\$(jq_ events.0.kind)\" = journal ]"
E=$(last id goods_receipt $R)
code=$(api $A/events/$E)
check "one event with its whole payload ($code)" "[ $code = 200 ] && [ \"\$(jq_ event.key)\" = goods_receipt:$R ] && [ \"\$(jq_ event.payload.lines)\" = 3 ] && [ \"\$(jq_ event.delivery.status)\" = pending ]"
check "an unknown event: 404; a bad status: 422; GET on a verb: 405" "[ \$(api $A/events/99999999) = 404 ] && [ \$(api \"$A/events?status=lost\") = 422 ] && [ \$(api $A/events/$E/delivered) = 405 ]"
code=$(api -X POST -H 'Content-Type: application/json' -d '{"error":"The period 2026-12 is closed."}' $A/events/$E/failed)
check "a failed attempt keeps it pending, with the error and the count ($code)" "[ $code = 200 ] && [ \"\$(jq_ event.delivery.status)|\$(jq_ event.delivery.attempts)|\$(jq_ event.delivery.last_error)\" = 'pending|1|The period 2026-12 is closed.' ]"
code=$(api -X POST -H 'Content-Type: application/json' -d '{"error":"The period 2026-12 is closed.","final":true}' $A/events/$E/failed)
check "a final failure marks it failed and is logged for a person ($code)" "[ \"\$(jq_ event.delivery.status)|\$(jq_ event.delivery.attempts)\" = 'failed|2' ] && [ \$(sql \"select count(*) from app.activity_log where action='accounting_event_failed' and entity_id=$E and source='api'\") = 1 ]"
code=$(api -X POST -H 'Content-Type: application/json' -d '{"note":"period reopened"}' $A/events/$E/requeue)
check "requeued: pending again ($code)" "[ $code = 200 ] && [ \"\$(jq_ event.delivery.status)\" = pending ]"
check "delivered needs the ledger and its record id (422)" "[ \$(api -X POST -H 'Content-Type: application/json' -d '{\"ledger\":\"maluos-gl\"}' $A/events/$E/delivered) = 422 ] && [ \"\$(jq_ error.field)\" = record_id ]"
code=$(api -X POST -H 'Content-Type: application/json' -d '{"ledger":"maluos-gl","record_type":"journal_entry","record_id":"JE-000123","url":"https://gl.example/journal/123"}' $A/events/$E/delivered)
check "delivered: the ledger's id is kept on the event's delivery ($code)" "[ $code = 200 ] && [ \"\$(sql \"select status || '|' || ledger || '|' || ledger_record_type || '|' || ledger_record_id || '|' || (delivered_at is not null) || '|' || (last_error is null) from app.accounting_event_deliveries where event_id=$E\")\" = 'delivered|maluos-gl|journal_entry|JE-000123|true|true' ]"
code=$(api -X POST -H 'Content-Type: application/json' -d '{"ledger":"maluos-gl","record_id":"JE-000123"}' $A/events/$E/delivered)
check "saying so again is harmless ($code, unchanged)" "[ $code = 200 ] && [ \"\$(jq_ unchanged)\" = true ]"
code=$(api -X POST -H 'Content-Type: application/json' -d '{"ledger":"maluos-gl","record_id":"JE-000999"}' $A/events/$E/delivered)
check "a different record for a delivered event: 409, naming the one it has" "[ $code = 409 ] && [ \"\$(jq_ error.record_id)\" = JE-000123 ]"
check "a delivered event cannot fail, be skipped or be requeued (409)" "[ \$(api -X POST -H 'Content-Type: application/json' -d '{\"error\":\"x\"}' $A/events/$E/failed) = 409 ] && [ \$(api -X POST -H 'Content-Type: application/json' -d '{\"reason\":\"x\"}' $A/events/$E/skip) = 409 ] && [ \$(api -X POST $A/events/$E/requeue) = 409 ]"
E2=$(last id goods_receipt $D)
check "skip needs a reason (422)" "[ \$(api -X POST $A/events/$E2/skip) = 422 ]"
code=$(api -X POST -H 'Content-Type: application/json' -d '{"reason":"Entered in the ledger by hand before the outbox."}' $A/events/$E2/skip)
check "skipped, with the reason, and logged ($code)" "[ \"\$(sql \"select status || '|' || note from app.accounting_event_deliveries where event_id=$E2\")\" = 'skipped|Entered in the ledger by hand before the outbox.' ] && [ \$(sql \"select count(*) from app.activity_log where action='accounting_event_skipped' and entity_id=$E2\") = 1 ]"
check "a skipped event is not delivered until requeued (409)" "[ \$(api -X POST -H 'Content-Type: application/json' -d '{\"ledger\":\"maluos-gl\",\"record_id\":\"JE-1\"}' $A/events/$E2/delivered) = 409 ]"
api "$A/events?status=pending&limit=500" >/dev/null
check "neither is offered as pending any more" "! grep -q '\"key\":\"goods_receipt:$R\"' $T/api.json && ! grep -q '\"key\":\"goods_receipt:$D\"' $T/api.json"
check "the token's use is counted" "[ \$(sql \"select use_count from app.accounting_tokens where label='SMOKE connector'\") -gt 10 ]"
TID=$(sql "select id from app.accounting_tokens where label='SMOKE connector'")
php scripts/accounting-token.php revoke $TID >/dev/null
check "a revoked token: 401" "[ \$(api $A/whoami) = 401 ]"

echo "== the receipts posted before the outbox"
B0=$(sql "select count(*) from app.goods_receipts g where status='posted' and not exists (select 1 from app.accounting_events e where e.event_key = 'goods_receipt:' || g.id) and exists (select 1 from app.goods_receipt_lines l where l.goods_receipt_id=g.id and round(l.qty_base*l.unit_cost_base,2) > 0)")
php scripts/accounting-outbox.php backfill > $T/backfill.out 2>&1; cat $T/backfill.out
check "the backfill writes one journal for each ($B0)" "grep -q \"Receipts: $B0 journal\" $T/backfill.out"
check "every journal's amount is its receipt's quantity × cost, plus its shipping" "[ \$(sql \"select count(*) from app.accounting_events e where e.source_type='goods_receipt' and e.amount <> (select sum(round(l.qty_base*l.unit_cost_base,2) + l.shipping_cost) from app.goods_receipt_lines l where l.goods_receipt_id=e.source_id)\") = 0 ]"
php scripts/accounting-outbox.php backfill > $T/backfill2.out 2>&1
check "running it again writes nothing" "grep -q 'Receipts: 0 journal' $T/backfill2.out"

check "no PHP error was logged" "! grep -Ei 'fatal|warning|notice|deprecated|uncaught' $T/php.log"
echo; echo "$pass passed, $fail failed"; [ $fail = 0 ]
