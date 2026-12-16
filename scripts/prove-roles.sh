#!/usr/bin/env bash
# Proves user roles (db/024_roles.sql; docs/20-user-roles.md) on a scratch database, standalone under php -S:
#   1. the catalogue: eleven roles, one admin, every function with its read and write right, the kernel's document shape;
#   2. one user per role, and one holding two: for every menu item, the menu shows it exactly when the screen opens (200)
#      and hides it exactly when the screen refuses (403) — the menu and the gates agree, for every role;
#   3. writes: each function's save endpoint answers its own role (anything but 403) and refuses the others (403);
#      a person holding two roles gets both; the viewer changes nothing; purchase orders are approved by purchasing,
#      adjustments and counts by the admin only;
#   4. the Users screen: roles are a set, shown as "cidery, <function>"; the last admin cannot lose the admin role.
# Reads DB_NAME and APP_INTERNAL_PORT from config/.env (a scratch checkout's — it refuses the live database).
set -u
cd "$(dirname "$0")/.."
PORT=$(grep -E '^APP_INTERNAL_PORT=' config/.env | cut -d= -f2)
DB=$(grep -E '^DB_NAME=' config/.env | cut -d= -f2)
case "$DB" in *_dev|*_prove*) ;; *) echo "refusing to run against $DB: a proof writes — only a *_dev or *_prove* database" >&2; exit 2;; esac
if grep -qE '^OS_ENABLED=1' config/.env; then echo "this proof signs in through the standalone login: unset OS_ENABLED in the scratch config/.env" >&2; exit 2; fi
PGPW=$(grep -E '^DB_PASSWORD=' config/.env | cut -d= -f2-); PGU=$(grep -E '^DB_USER=' config/.env | cut -d= -f2-)
pass=0; fail=0
ok()  { pass=$((pass+1)); [ "${QUIET:-0}" = 1 ] || echo "ok   $1"; }
bad() { fail=$((fail+1)); echo "FAIL $1"; }
check(){ if eval "$2"; then ok "$1"; else bad "$1"; fi; }
sql() { PGPASSWORD=$PGPW psql -h 127.0.0.1 -U "$PGU" -d "$DB" -At -c "$1"; }
T=$(mktemp -d); LOG=$T/php.log
ROLES="admin purchasing receiving inventory processing packaging quality compliance sales shipping viewer"

echo "== 1. the catalogue"
check "eleven roles, exactly one admin" "[ \"\$(sql \"select count(*) || ' ' || count(*) filter (where is_admin) from app.app_roles\")\" = '11 1' ]"
check "the old keys are gone (owner, production)" "[ \$(sql \"select count(*) from app.app_roles where role_key in ('owner','production')\") = 0 ]"
for f in purchasing receiving inventory processing packaging quality compliance sales shipping; do
  check "$f holds $f.read and $f.write" "[ \$(sql \"select count(*) from app.app_role_rights where role_key='$f' and right_key in ('$f.read','$f.write')\") = 2 ]"
  check "$f holds no other function's write" "[ \$(sql \"select count(*) from app.app_role_rights where role_key='$f' and right_key like '%.write' and right_key <> '$f.write'\") = 0 ]"
done
check "the viewer holds every read and no write" "[ \"\$(sql \"select count(*) filter (where right_key like '%.read') || ' ' || count(*) filter (where right_key not like '%.read') from app.app_role_rights where role_key='viewer'\")\" = \"\$(sql \"select count(*) from app.app_rights where right_key like '%.read'\") 0\" ]"
check "the admin holds every right" "[ \$(sql \"select count(*) from app.app_role_rights where role_key='admin'\") = \$(sql 'select count(*) from app.app_rights') ]"
check "no user is left on a role the catalogue does not offer" "[ \$(sql \"select count(*) from app.users u where exists (select 1 from unnest(u.roles) r where r not in (select role_key from app.app_roles)) or u.roles = '{}'\") = 0 ]"

echo "== 2. the menu and the screens agree, role by role"
HASH=$(php -r "echo password_hash('owner-dev-password', PASSWORD_BCRYPT, ['cost' => 10]);")
sql "INSERT INTO app.users (email, display_name, password_hash, role, roles, status, email_verified_at)
     SELECT 't-' || k || '@cidery.test', 'Test ' || k, '$HASH', split_part(k, '+', 1), string_to_array(k, '+'), 'active', now()
       FROM unnest(string_to_array('$(echo $ROLES | tr ' ' ',')' || ',purchasing+sales', ',')) k
     ON CONFLICT ((lower(email))) DO UPDATE SET password_hash = EXCLUDED.password_hash, role = EXCLUDED.role, roles = EXCLUDED.roles, status = 'active'" >/dev/null
sql "DELETE FROM app.login_attempts" >/dev/null 2>&1
check "user_has_right() answers from the set" "[ \"\$(sql \"select app.user_has_right(id,'purchasing.write') || '' || app.user_has_right(id,'receiving.write') from app.users where email='t-purchasing@cidery.test'\")\" = truefalse ]"
check "a person holding purchasing, receiving and inventory sees no Setup, Reports or Planning group, and Items under Purchasing" "php -r 'require \"app/navigation.php\"; foreach (navigation_groups() as \$g) foreach (\$g[\"items\"] as \$i) echo \$g[\"label\"], \"|\", implode(\",\", \$i[\"rights\"] ?? []), \"|\", \$i[\"screen\"], PHP_EOL;' | awk -F'|' '\$1==\"Setup\"||\$1==\"Reports\"||\$1==\"Planning\"' | grep -vE 'setup.read|reports.read|planning.read|cidery.admin|processing.read|sales.read' | wc -l | grep -qx 0 && php -r 'require \"app/navigation.php\"; foreach (navigation_groups() as \$g) if (\$g[\"label\"]===\"Purchasing\") echo implode(\",\", array_column(\$g[\"items\"], \"screen\"));' | grep -q 'items-list,item-classes-list'"
php -S 127.0.0.1:$PORT -t html html/_router.php >$LOG 2>&1 & PHP_PID=$!
trap 'kill $PHP_PID 2>/dev/null; rm -rf $T' EXIT
sleep 1.5
B="http://127.0.0.1:$PORT"
login() { local jar=$T/jar-$1; local t; t=$(curl -s -b $jar -c $jar $B/login | grep -o 'name="csrf_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
  curl -s -o /dev/null -w '%{http_code}' -b $jar -c $jar -X POST --data-urlencode "csrf_token=$t" --data-urlencode "email=t-$1@cidery.test" --data-urlencode "password=owner-dev-password" --data-urlencode "next=/" $B/login; }
# the menu as data: screen <tab> url <tab> rights (comma list, empty = everyone)
php -r 'require "app/navigation.php"; foreach (navigation_groups() as $g) foreach ($g["items"] as $i) echo $i["screen"], "\t", $i["url"], "\t", implode(",", $i["rights"] ?? []), "\n";' > $T/nav.tsv
for who in $ROLES purchasing+sales; do
  code=$(login $who); [ "$code" = 302 -o "$code" = 303 ] || { bad "$who signs in ($code)"; continue; }
  jar=$T/jar-$who
  curl -s -b $jar "$B/" > $T/home-$who.html
  sql "select distinct rr.right_key from app.users u join app.app_role_rights rr on rr.role_key = any (u.roles) where u.email='t-$who@cidery.test'" > $T/rights-$who
  wrong=0; shown=0
  while IFS=$'\t' read -r screen url rights; do
    may=0
    if [ -z "$rights" ]; then may=1; else for r in ${rights//,/ }; do grep -qx "$r" $T/rights-$who && may=1; done; fi
    grep -q "id=\"nav-$screen\"" $T/home-$who.html && inmenu=1 || inmenu=0
    code=$(curl -s -o /dev/null -w '%{http_code}' -b $jar "$B$url")
    [ $inmenu = 1 ] && shown=$((shown+1))
    if [ $may = 1 ]; then [ $inmenu = 1 ] && [ "$code" = 200 ] || { wrong=$((wrong+1)); echo "     $who: $screen ($url) should open: menu=$inmenu http=$code"; }
    else [ $inmenu = 0 ] && [ "$code" = 403 ] || { wrong=$((wrong+1)); echo "     $who: $screen ($url) should be refused: menu=$inmenu http=$code"; }; fi
  done < $T/nav.tsv
  check "$who: the menu shows $shown of $(wc -l < $T/nav.tsv) items and every screen answers as the menu says" "[ $wrong = 0 ]"
done
check "purchasing sees Purchase Orders and Vendors and not Batches, Customer orders or Users" "grep -q 'id=\"nav-purchase-orders-list\"' $T/home-purchasing.html && grep -q 'id=\"nav-suppliers-list\"' $T/home-purchasing.html && ! grep -q 'id=\"nav-batches-list\"' $T/home-purchasing.html && ! grep -q 'id=\"nav-orders-list\"' $T/home-purchasing.html && ! grep -q 'id=\"nav-users-list\"' $T/home-purchasing.html"
check "a group with nothing to show is dropped (purchasing has no Quality group)" "! grep -q 'id=\"nav-group-quality\"' $T/home-purchasing.html && grep -q 'id=\"nav-group-quality\"' $T/home-viewer.html"
check "the header names the roles as application, function" "grep -q 'cidery, purchasing' $T/home-purchasing+sales.html && grep -q 'cidery, sales' $T/home-purchasing+sales.html"
curl -s -b $T/jar-purchasing "$B/index.php" > $T/dash-purchasing.html; curl -s -b $T/jar-viewer "$B/index.php" > $T/dash-viewer.html   # php -S routes / to the stub; Apache serves index.php
check "the dashboard shows a card only to a holder of its right" "grep -q 'dashboard-stat-orders-open' $T/dash-purchasing.html && ! grep -q 'dashboard-stat-batches-active' $T/dash-purchasing.html && ! grep -q 'dashboard-recent-table' $T/dash-purchasing.html && grep -q 'dashboard-recent-table' $T/dash-viewer.html && grep -q 'dashboard-stat-batches-active' $T/dash-viewer.html"

echo "== 3. writes"
post() { local who=$1 path=$2; local jar=$T/jar-$who; local t; t=$(curl -s -b $jar "$B/settings/profile" | grep -o 'name="csrf_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
  curl -s -o /dev/null -w '%{http_code}' -b $jar -H 'HX-Request: true' -X POST --data-urlencode "csrf_token=$t" "$B$path"; }
# endpoint <space> the roles that may (admin always may)
while read -r path may; do
  for who in $ROLES; do
    code=$(post $who $path)
    if [ $who = admin ] || echo " $may " | grep -q " $who "; then [ "$code" != 403 ] && [ "$code" != 500 ] && ok "$who may POST $path ($code)" || bad "$who may POST $path ($code)"
    else [ "$code" = 403 ] && ok "$who is refused POST $path" || bad "$who is refused POST $path ($code)"; fi
  done
done <<'ROWS'
/purchase-orders/save purchasing
/purchase-orders/999999/approve purchasing
/suppliers/save purchasing
/items/save purchasing
/item-classes/save purchasing
/receipts/save receiving
/transfers/save inventory
/adjustments/save inventory
/adjustments/999999/approve
/counts/save inventory
/counts/999999/approve
/production-orders/save processing
/press-runs/save processing
/vessels/save processing
/reservations/save processing packaging
/packaging-runs/save packaging
/packaging-configs/save packaging
/orders/999999/package/save packaging
/lab/save quality
/ttb-reports/save compliance
/reason-codes/save compliance
/orders/save sales
/customers/save sales compliance
/orders/999999/ship shipping compliance
/removals/save shipping compliance
/users/save
/premises/save
/settings/client/save
ROWS
check "a person holding purchasing and sales may do both and nothing else" "[ \$(post purchasing+sales /suppliers/save) != 403 ] && [ \$(post purchasing+sales /orders/save) != 403 ] && [ \$(post purchasing+sales /receipts/save) = 403 ] && [ \$(post purchasing+sales /users/save) = 403 ]"
PICK() { curl -s -o /dev/null -w '%{http_code}' -b $T/jar-$1 "$B/pick/?source=$2"; }
check "the record picker follows the rights (supplier: purchasing yes, sales no, viewer no)" "[ \$(PICK purchasing supplier) = 200 ] && [ \$(PICK sales supplier) = 403 ] && [ \$(PICK viewer supplier) = 403 ] && [ \$(PICK sales customer) = 200 ]"

echo "== 4. the Users screen"
curl -s -b $T/jar-admin "$B/users/" > $T/users.html
check "the list shows each role as application, function" "grep -q 'cidery, purchasing' $T/users.html && grep -q 'cidery, admin' $T/users.html"
curl -s -b $T/jar-admin "$B/users/new" > $T/user-new.html
check "the invite form offers every role as a checkbox" "[ \$(grep -c 'name=\"roles\[\]\"' $T/user-new.html) = 11 ]"
CSRF=$(grep -o 'name="csrf_token" value="[^"]*"' $T/user-new.html | head -1 | sed 's/.*value="//;s/"//')
UID2=$(sql "select id from app.users where email='t-viewer@cidery.test'")
code=$(curl -s -o /dev/null -w '%{http_code}' -b $T/jar-admin -H 'HX-Request: true' -X POST --data-urlencode "csrf_token=$CSRF" --data-urlencode 'roles[]=receiving' --data-urlencode 'roles[]=inventory' "$B/users/$UID2/role")
check "the admin gives a person two roles ($code)" "[ \"\$(sql \"select role || ' ' || roles::text from app.users where id=$UID2\")\" = 'receiving {receiving,inventory}' ]"
check "the change is logged with the roles before and after" "sql \"select before::text || after::text from app.activity_log where action='user_role_set' and entity_id=$UID2 order by id desc limit 1\" | grep -q 'viewer.*receiving.*inventory'"
code=$(curl -s -o /dev/null -w '%{http_code}' -b $T/jar-admin -H 'HX-Request: true' -X POST --data-urlencode "csrf_token=$CSRF" "$B/users/$UID2/role")
check "no role at all is refused ($code)" "[ $code = 422 ]"
code=$(curl -s -o /dev/null -w '%{http_code}' -b $T/jar-admin -H 'HX-Request: true' -X POST --data-urlencode "csrf_token=$CSRF" --data-urlencode 'role=cidery, viewer' "$B/users/$UID2/role")
check "a role named as 'cidery, viewer' is understood (the assistant's wording) ($code)" "[ \"\$(sql \"select roles::text from app.users where id=$UID2\")\" = '{viewer}' ]"
sql "UPDATE app.users SET status='disabled' WHERE 'admin' = ANY (roles) AND email <> 't-admin@cidery.test'" >/dev/null
AID=$(sql "select id from app.users where email='t-admin@cidery.test'")
code=$(curl -s -o /dev/null -w '%{http_code}' -b $T/jar-admin -H 'HX-Request: true' -X POST --data-urlencode "csrf_token=$CSRF" --data-urlencode 'roles[]=viewer' "$B/users/$AID/role")
check "the last active admin cannot lose the admin role ($code)" "[ $code = 422 ] && [ \"\$(sql \"select roles::text from app.users where id=$AID\")\" = '{admin}' ]"
sql "UPDATE app.users SET status='active' WHERE 'admin' = ANY (roles)" >/dev/null
check "php logged no error" "! grep -qiE 'fatal|warning|uncaught|PDOException' $LOG"

echo; echo "$pass passed, $fail failed"
[ $fail = 0 ]
