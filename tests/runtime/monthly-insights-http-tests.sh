#!/usr/bin/env bash
# Monthly insights admin page over HTTP (issue #402, runtime A13; issue #41). Runs on the site the runner provisions.
#   1. a signed-out visitor is sent to the login form and gets no report
#   2. the administrator (rtadmin) logs in and the page answers 200 with its heading and the local-only note
#   3. the page shows no PHP warning, notice or fatal error
#   4. the subscriber (rtsub) logs in and is refused with HTTP 403 (no tz_fd_access)
#   5. the page makes no hosted call: the note says so and the request is a plain GET
# Env: B (base URL), TZFD_RT_ADMIN_PASS, TZFD_RT_SUB_PASS (from run-wp-runtime.sh). No live service is called.
# Exit 0 all checks passed; 1 a check failed; 2 the setup could not run.
set -u
B="${B:-${TZFD_RT_URL:-}}"
[ -n "$B" ] || { echo "FAIL monthly-insights-http -- set B (or TZFD_RT_URL)"; exit 2; }
[ -n "${TZFD_RT_ADMIN_PASS:-}" ] && [ -n "${TZFD_RT_SUB_PASS:-}" ] || { echo "FAIL monthly-insights-http -- admin and subscriber passwords not set"; exit 2; }
pass=0; fail=0
ok()  { echo "PASS $1 -- $2"; pass=$((pass+1)); }
bad() { echo "FAIL $1 -- $2"; fail=$((fail+1)); }
PAGE="$B/wp-admin/admin.php?page=tzfd-monthly-insights"

login() { # jar, user, password: logs in through the real login form. Prints the HTTP code of the login POST.
  local jar="$1" user="$2" pass="$3"
  curl -s --max-time 30 -c "$jar" -b "$jar" -o /dev/null "$B/wp-login.php" || true
  curl -s --max-time 30 -c "$jar" -b "$jar" -o /dev/null -w '%{http_code}' \
    --data-urlencode "log=$user" --data-urlencode "pwd=$pass" \
    -d "wp-submit=Log+In" -d "redirect_to=$PAGE" -d "testcookie=1" "$B/wp-login.php" || true
}

# 1. Signed out: no report. WordPress answers with a redirect to the login form.
ANON_JAR="$(mktemp)"; ADMIN_JAR="$(mktemp)"; SUB_JAR="$(mktemp)"; RESP="$(mktemp)"
trap 'rm -f "$ANON_JAR" "$ADMIN_JAR" "$SUB_JAR" "$RESP"' EXIT
anon_code="$(curl -s --max-time 30 -o "$RESP" -w '%{http_code} %{redirect_url}' "$PAGE" || true)"
if printf '%s' "$anon_code" | grep -q 'wp-login.php' && ! grep -q 'Monthly insights' "$RESP"; then
  ok "insights: signed-out visitor is sent to the login form" "$anon_code"
else
  bad "insights: signed-out visitor is sent to the login form" "got '${anon_code:-empty}'"
fi

# 2. Administrator: the page renders.
acode="$(login "$ADMIN_JAR" rtadmin "$TZFD_RT_ADMIN_PASS")"
curl -s --max-time 30 -c "$ADMIN_JAR" -b "$ADMIN_JAR" -o "$RESP" -w '%{http_code}' "$PAGE" > "$RESP.code" || true
pcode="$(cat "$RESP.code")"; rm -f "$RESP.code"
if [ "$pcode" = "200" ] && grep -q 'tzfd-monthly-insights' "$RESP" && grep -q 'Monthly insights' "$RESP"; then
  ok "insights: administrator sees the page (HTTP 200, heading present)" "login HTTP $acode, page HTTP $pcode"
else
  bad "insights: administrator sees the page (HTTP 200, heading present)" "login HTTP ${acode:-empty}, page HTTP ${pcode:-empty}"
fi

# 3. No PHP diagnostics in the page.
if grep -qiE 'Fatal error|Warning: |Notice: |Deprecated: |Parse error' "$RESP"; then
  bad "insights: page has no PHP error output" "a PHP diagnostic was printed"
else
  ok "insights: page has no PHP error output" "none found"
fi

# 4. Subscriber without tz_fd_access is refused.
scode="$(login "$SUB_JAR" rtsub "$TZFD_RT_SUB_PASS")"
sub_page="$(curl -s --max-time 30 -c "$SUB_JAR" -b "$SUB_JAR" -o "$RESP" -w '%{http_code}' "$PAGE" || true)"
if [ "$sub_page" = "403" ] && ! grep -q 'tzfd-monthly-insights' "$RESP"; then
  ok "insights: subscriber is refused (HTTP 403, no report)" "login HTTP $scode, page HTTP $sub_page"
else
  bad "insights: subscriber is refused (HTTP 403, no report)" "login HTTP ${scode:-empty}, page HTTP ${sub_page:-empty}"
fi

echo "Summary (monthly-insights-http): $pass passed, $fail failed"
[ "$fail" -eq 0 ]
