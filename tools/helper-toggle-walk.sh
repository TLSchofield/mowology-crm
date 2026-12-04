#!/usr/bin/env bash
# tools/helper-toggle-walk.sh — LOCAL ONLY. For each helper toggle: invite a helper through the Helpers page, sign in as that helper,
# and check the page it must open opens and the pages it must NOT open are refused (the matrix from tools/helper-reach.php).
#   LOCAL_URL=http://127.0.0.1:8793 ADMIN_EMAIL=admin@local.test ADMIN_PASSWORD=... tools/helper-toggle-walk.sh
# Refuses any host that is not 127.0.0.1/localhost. Sets the helper's password straight in the LOCAL database (never production).
set -uo pipefail
URL="${LOCAL_URL:-http://127.0.0.1:8793}"
case "$URL" in http://127.0.0.1:*|http://localhost:*) ;; *) echo "REFUSED: local sites only" >&2; exit 2;; esac
MB="${MYSQL_BIN:-/Applications/MAMP/Library/bin/mysql80/bin}"; SOCK="${LOCAL_SOCK:-$HOME/.mowology-local/mysql.sock}"
SQL() { "$MB/mysql" --no-defaults --socket="$SOCK" -uroot mowology_local -N -e "$1"; }
PHPBIN="${PHP_BIN:-/Applications/MAMP/bin/php/php8.3.30/bin/php}"
PW='Local-Walk-Helper-1!'; HASH="$("$PHPBIN" -r 'echo password_hash($argv[1], PASSWORD_DEFAULT);' "$PW")"
login() { local jar="$1" email="$2" pass="$3"; rm -f "$jar"; local t; t=$(curl -s -c "$jar" "$URL/loginAuth/login.php" | grep -o 'name="csrf_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//');
  curl -s -b "$jar" -c "$jar" -o /dev/null --data-urlencode "email=$email" --data-urlencode "password=$pass" --data-urlencode "csrf_token=$t" "$URL/loginAuth/login.php"; }
code() { curl -s -b "$1" -o /dev/null -w "%{http_code}" "$URL$2"; }
login /tmp/hw-admin.txt "${ADMIN_EMAIL:?}" "${ADMIN_PASSWORD:?}"
must_open() { case "$1" in schedule) echo jobs/index.php;; clients) echo clients_appstack.php;; quotes_invoices) echo invoices/index.php;; receipts) echo expenses_appstack.php;; books) echo accounting/reports.php;; esac; }
ALL="/crm/jobs/index.php /crm/clients_appstack.php /crm/invoices/index.php /crm/expenses_appstack.php /crm/accounting/reports.php"
NEVER="/crm/users_appstack.php /crm/settings.php /crm/helpers_appstack.php"
fail=0; echo "toggle | must open | opens also | refused"
for g in schedule clients quotes_invoices receipts books; do
  email="walk-$g-$$@helper.test"
  tok=$(curl -s -b /tmp/hw-admin.txt "$URL/crm/helpers_appstack.php" | grep -o 'name="csrf_token" value="[^"]*"' | head -1 | sed 's/.*value="//;s/"//')
  curl -s -b /tmp/hw-admin.txt -c /tmp/hw-admin.txt -o /dev/null --data-urlencode "csrf_token=$tok" -d action=invite --data-urlencode "name=Walk $g" --data-urlencode "email=$email" -d "g_$g=1" "$URL/crm/helpers_appstack.php"
  SQL "UPDATE users SET password_hash='$HASH' WHERE email='$email'"
  login /tmp/hw-h.txt "$email" "$PW"
  opens=""; refused=""
  for p in $ALL $NEVER; do c=$(code /tmp/hw-h.txt "$p"); if [ "$c" = 200 ]; then opens="$opens ${p##*/crm/}"; else refused="$refused ${p##*/crm/}($c)"; fi; done
  must="$(must_open "$g")"
  case "$opens" in *"$must"*) ok=ok;; *) ok="FAIL(must open $must)"; fail=1;; esac
  for n in $NEVER; do case "$opens" in *"${n#/crm/}"*) ok="FAIL(opened ${n#/crm/})"; fail=1;; esac; done
  echo "$g | $ok | opens:$opens | refused:$refused"
done
exit $fail
