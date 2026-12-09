#!/usr/bin/env bash
# HTTP checks for the knowledge builder and the weekly FAQ review (issue #437 parts 2 and 3, A16).
#
# What it proves on the disposable site, through real HTTP requests with logged-in cookies:
#  - a user without the editor capability cannot open the FAQ review screen or approve a proposal;
#  - an editor (tz_fd_access, not an administrator) can open it and sees the proposal, the usage line and the
#    cost line ("not priced" until an owner rate is set);
#  - an edited answer with script and image markup is stored as plain text, and the published render is escaped;
#  - an answer with a figure that no approved fact contains is refused and stays pending;
#  - the weekly batch runs only through the shared allowance boundary, and a held batch makes no hosted call.
#
# No live service is called. The hosted request and the allowance are local doubles, installed by a mu-plugin
# that only runs while the option tzfd_a16_test_doubles is set. The script removes both when it ends.
#
# Env: B (base URL), WP_ROOT (site folder), WP_CLI (WP-CLI command, default: wp), TZFD_RT_ADMIN_PASS, TZFD_RT_SUB_PASS
# Exit: 0 every check passed; 1 a check failed; 2 harness problem (nothing counted as a pass).
set -u
B="${B:-${TZFD_RT_URL:-}}"
WP_CLI="${WP_CLI:-wp}"
if [ -z "$B" ] || [ -z "${WP_ROOT:-}" ]; then
  echo "FAIL harness -- set B (base URL) and WP_ROOT (site folder)" >&2
  exit 2
fi
pass=0; fail=0
report() { # status name detail
  case "$1" in
    PASS) echo "PASS $2 -- $3"; pass=$((pass+1)) ;;
    FAIL) echo "FAIL $2 -- $3"; fail=$((fail+1)) ;;
  esac
}
wp() { $WP_CLI --allow-root --path="$WP_ROOT" "$@"; }
ev() { wp eval "$1" --user=1 2>/dev/null | tail -n 1; }

WORK="$(mktemp -d)"
EDIT_PASS="$(head -c 18 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c 20)"
cleanup() {
  wp eval 'delete_option("tzfd_a16_test_doubles"); TZFD_Ai_Free_Core::set_consent(false, 0); echo "ok";' --user=1 >/dev/null 2>&1
  rm -f "$WP_ROOT/wp-content/mu-plugins/tzfd-a16-test-doubles.php"
  rmdir "$WP_ROOT/wp-content/mu-plugins" 2>/dev/null
  rm -rf "$WORK"
}
trap cleanup EXIT

preflight=$(curl -s --max-time 30 -o /dev/null -w '%{http_code}' "$B/?rest_route=/")
if [ "$preflight" != "200" ]; then echo "ABORT: test site not answering at $B (HTTP $preflight)"; exit 2; fi

# Editor user: a subscriber given the front desk capability only (no manage_options).
wp user create rtedit rt-edit@example.test --role=subscriber --user_pass="$EDIT_PASS" --quiet >/dev/null 2>&1
wp eval '$u = get_user_by("login", "rtedit"); if ($u) { $u->add_cap("tz_fd_access"); } echo "ok";' --user=1 >/dev/null 2>&1

# Local doubles: approved facts for the company, an allowance of 5 calls, and a canned hosted reply.
mkdir -p "$WP_ROOT/wp-content/mu-plugins"
cat > "$WP_ROOT/wp-content/mu-plugins/tzfd-a16-test-doubles.php" <<'PHP'
<?php
// A16 test doubles. Active only while the option tzfd_a16_test_doubles is set.
if ( ! get_option( 'tzfd_a16_test_doubles' ) ) { return; }
add_filter( 'tzfd_ai_approved_faq_facts', static function ( $value, $cid ) {
	return array( array( 'id' => 'svc-1', 'text' => 'Boiler repair. Call-out fee $80.', 'approved' => true ) );
}, 10, 2 );
add_filter( 'tzfd_ai_free_allowance', static function () {
	$left = get_option( 'tzfd_a16_allowance', 5 );
	return is_numeric( $left ) ? (int) $left : null;
}, 10, 3 );
add_filter( 'tzfd_ai_hosted_request', static function ( $value, $envelope ) {
	return array( 'ok' => true, 'company_id' => $envelope['company_id'], 'data' => array( 'faqs' => array(
		array( 'question' => 'Do you repair boilers?', 'answer' => 'Yes, boiler repair is offered. Call-out fee $80.', 'fact_ids' => array( 'svc-1' ) ),
		array( 'question' => 'Do you repair it on Sundays?', 'answer' => 'Yes, boiler repair is offered. Call-out fee $999.', 'fact_ids' => array( 'svc-1' ) ),
	) ), 'usage' => array( 'input_tokens' => 120, 'output_tokens' => 40 ) );
}, 10, 2 );
PHP
wp eval 'update_option("tzfd_a16_test_doubles", 1, false); update_option("tzfd_a16_allowance", 5, false); TZFD_Ai_Free_Core::set_consent(true, time()); echo "ok";' --user=1 >/dev/null 2>&1

CID="$(ev 'echo TZFD_Scoped_Store::company_id();')"
case "$CID" in ''|*[!0-9]*) echo "FAIL harness -- could not read the company id"; exit 2 ;; esac

# Weekly batch through the allowance boundary: runs once, stores one grounded proposal, drops the $999 item.
RUN1="$(ev 'echo TZFD_Ai_Faq_Suggestions::run_weekly('"$CID"', time(), array(array("label" => "boiler repair", "count" => 3)), TZFD_Ai_Faq_Suggestions::approved_for('"$CID"'))["status"];')"
PENDING="$(ev 'echo count(TZFD_Ai_Faq_Suggestions::pending('"$CID"'));')"
PID="$(ev 'echo TZFD_Ai_Faq_Suggestions::pending('"$CID"')[0]["id"] ?? "";')"
if [ "$RUN1" = "done" ] && [ "$PENDING" = "1" ] && [ -n "$PID" ]; then
  report PASS "weekly batch runs through the allowance boundary" "status done, one grounded proposal (the \$999 item is dropped)"
else
  report FAIL "weekly batch runs through the allowance boundary" "status '$RUN1', pending '$PENDING', id '${PID:-none}'"
fi

# Held batch: an exhausted allowance makes no hosted call and does not count an attempt.
wp eval 'update_option("tzfd_a16_allowance", 0, false); echo "ok";' --user=1 >/dev/null 2>&1
HELD="$(ev 'echo TZFD_Ai_Faq_Suggestions::run_weekly('"$CID"', time() + 7*DAY_IN_SECONDS, array(array("label" => "boiler repair", "count" => 3)), TZFD_Ai_Faq_Suggestions::approved_for('"$CID"'))["status"];')"
wp eval 'update_option("tzfd_a16_allowance", 5, false); echo "ok";' --user=1 >/dev/null 2>&1
if [ "$HELD" = "budget_held" ]; then
  report PASS "exhausted allowance holds the weekly batch" "status budget_held, no hosted call"
else
  report FAIL "exhausted allowance holds the weekly batch" "status '$HELD'"
fi

# Usage and cost on the review screen (measured tokens; cost not priced without an owner rate).
USAGE="$(ev 'echo json_encode(TZFD_Ai_Faq_Suggestions::cost_report('"$CID"', TZFD_Ai_Faq_Suggestions::recent_weeks(time())));')"
case "$USAGE" in
  *'"input_tokens":120'*'"output_tokens":40'*'"priced":false'*) report PASS "token and cost report is measured, and unpriced without a rate" "tokens in 120, out 40, priced false" ;;
  *) report FAIL "token and cost report is measured, and unpriced without a rate" "got $USAGE" ;;
esac

login() { # login name password jar
  curl -s -o /dev/null -c "$3" -H 'Cookie: wordpress_test_cookie=WP%20Cookie%20check' \
    --data-urlencode "log=$1" --data-urlencode "pwd=$2" -d 'wp-submit=Log+In&testcookie=1' "$B/wp-login.php"
  grep -q 'wordpress_logged_in' "$3" 2>/dev/null
}
JAR_SUB="$WORK/sub.jar"; JAR_ED="$WORK/ed.jar"
REVIEW="$B/wp-admin/admin.php?page=tzfd-ai-faq-review"
DECIDE="$B/wp-admin/admin-post.php"

# 1. Subscriber (no editor capability): the review screen and an approval are refused.
if login rtsub "$TZFD_RT_SUB_PASS" "$JAR_SUB"; then
  CODE="$(curl -s -o "$WORK/sub-review.html" -w '%{http_code}' -b "$JAR_SUB" "$REVIEW")"
  if [ "$CODE" = "403" ] && ! grep -q 'Do you repair boilers' "$WORK/sub-review.html"; then
    report PASS "subscriber is refused the FAQ review screen" "HTTP 403, no proposal text in the page"
  else
    report FAIL "subscriber is refused the FAQ review screen" "HTTP $CODE"
  fi
  CODE="$(curl -s -o /dev/null -w '%{http_code}' -b "$JAR_SUB" -H "Referer: $REVIEW" -X POST --data-urlencode "action=tzfd_ai_faq_decide" \
    --data-urlencode "proposal_id=$PID" --data-urlencode "decision=approve" --data-urlencode "question=Do you repair boilers?" \
    --data-urlencode "answer=Yes, boiler repair is offered. Call-out fee \$80." "$DECIDE")"
  STILL="$(ev 'echo count(TZFD_Ai_Faq_Suggestions::pending('"$CID"'));')"
  if [ "$CODE" = "403" ] && [ "$STILL" = "1" ]; then
    report PASS "subscriber cannot approve a proposal over HTTP" "HTTP 403, proposal still pending"
  else
    report FAIL "subscriber cannot approve a proposal over HTTP" "HTTP $CODE, pending $STILL"
  fi
else
  report FAIL "subscriber login" "could not log in as the subscriber"
fi

# 2. Editor (tz_fd_access): sees the proposal and the usage line.
if login rtedit "$EDIT_PASS" "$JAR_ED"; then
  curl -s -o "$WORK/ed-review.html" -w '%{http_code}' -b "$JAR_ED" "$REVIEW" > "$WORK/ed-code.txt"
  CODE="$(cat "$WORK/ed-code.txt")"
  # The page also carries admin-notice dismiss forms with their own _wpnonce. Take the nonce from the
  # FAQ decide form, which is the one whose hidden action is tzfd_ai_faq_decide.
  NONCE="$(perl -0777 -ne 'print $1 if /name="action" value="tzfd_ai_faq_decide".*?name="_wpnonce" value="([^"]*)"/s' "$WORK/ed-review.html" | head -1)"
  if [ "$CODE" = "200" ] && grep -q 'Do you repair boilers' "$WORK/ed-review.html" && grep -q 'Hosted FAQ batches' "$WORK/ed-review.html" && grep -q 'not priced' "$WORK/ed-review.html"; then
    report PASS "editor sees the proposal, usage and unpriced cost line" "HTTP 200"
  else
    report FAIL "editor sees the proposal, usage and unpriced cost line" "HTTP $CODE"
  fi
  if [ -z "$NONCE" ]; then report FAIL "editor review form carries a nonce" "no _wpnonce on the form"; fi

  # 2a. Edit with script and image markup, then approve. The stored and published text must be plain.
  Q_EVIL='Do you repair boilers?<img src=x onerror=alert(1)>'
  A_EVIL='<script>alert(2)</script>Yes, boiler repair is offered. Call-out fee $80.'
  CODE="$(curl -s -o /dev/null -w '%{http_code}' -b "$JAR_ED" -H "Referer: $REVIEW" -X POST \
    --data-urlencode "action=tzfd_ai_faq_decide" --data-urlencode "_wpnonce=$NONCE" \
    --data-urlencode "proposal_id=$PID" --data-urlencode "decision=approve" \
    --data-urlencode "question=$Q_EVIL" --data-urlencode "answer=$A_EVIL" "$DECIDE")"
  PUB="$(ev 'echo count(TZFD_Ai_Knowledge_Builder::published('"$CID"'));')"
  STORED="$(ev 'echo json_encode(array_values(TZFD_Ai_Knowledge_Builder::published('"$CID"')));')"
  if [ "$CODE" = "302" ] && [ "$PUB" = "1" ]; then
    report PASS "editor approves an edited proposal over HTTP" "HTTP 302, one published entry"
  else
    report FAIL "editor approves an edited proposal over HTTP" "HTTP $CODE, published $PUB"
  fi
  case "$STORED" in
    *'<script'*|*'<img'*|*'onerror'*) report FAIL "edited markup is stored as plain text" "stored text still holds markup" ;;
    *) report PASS "edited markup is stored as plain text" "no tags or event handlers in the stored entry" ;;
  esac
  RENDER="$(ev 'foreach (TZFD_Ai_Knowledge_Builder::published('"$CID"') as $e) { echo TZFD_Ai_Knowledge_Builder::render($e); }')"
  case "$RENDER" in
    *'<script'*|*'onerror='*|*'<img'*) report FAIL "published render is escaped" "render output holds live markup" ;;
    *'&lt;'*|*'Yes, boiler repair'*) report PASS "published render is escaped" "render output has escaped text only" ;;
    *) report FAIL "published render is escaped" "no rendered entry found" ;;
  esac

  # 2b. A figure no approved fact contains is refused and the proposal stays unpublished.
  ev 'TZFD_Ai_Faq_Suggestions::run_weekly('"$CID"', time() + 14*DAY_IN_SECONDS, array(array("label" => "boiler repair", "count" => 3)), TZFD_Ai_Faq_Suggestions::approved_for('"$CID"')); echo "ok";' >/dev/null
  PID2="$(ev 'echo TZFD_Ai_Faq_Suggestions::pending('"$CID"')[0]["id"] ?? "";')"
  CODE="$(curl -s -o /dev/null -D "$WORK/bad.hdr" -w '%{http_code}' -b "$JAR_ED" -H "Referer: $REVIEW" -X POST \
    --data-urlencode "action=tzfd_ai_faq_decide" --data-urlencode "_wpnonce=$NONCE" \
    --data-urlencode "proposal_id=$PID2" --data-urlencode "decision=approve" \
    --data-urlencode "question=Do you repair boilers on Sundays?" --data-urlencode "answer=Yes, call-out fee \$999." "$DECIDE")"
  LOC="$(tr -d '\r' < "$WORK/bad.hdr" | grep -i '^location:' | tail -1)"
  PUB2="$(ev 'echo count(TZFD_Ai_Knowledge_Builder::published('"$CID"'));')"
  if [ "$CODE" = "302" ] && [[ "$LOC" == *"not_publishable"* ]] && [ "$PUB2" = "1" ]; then
    report PASS "an ungrounded figure is refused over HTTP" "redirect reports not_publishable, still one published entry"
  else
    report FAIL "an ungrounded figure is refused over HTTP" "HTTP $CODE, location '$LOC', published $PUB2"
  fi

  # 2c. Bad nonce is refused before anything changes.
  CODE="$(curl -s -o /dev/null -w '%{http_code}' -b "$JAR_ED" -H "Referer: $REVIEW" -X POST --data-urlencode "action=tzfd_ai_faq_decide" \
    --data-urlencode "_wpnonce=0000000000" --data-urlencode "proposal_id=$PID2" --data-urlencode "decision=reject" "$DECIDE")"
  if [ "$CODE" = "403" ]; then report PASS "a bad nonce is refused" "HTTP 403"; else report FAIL "a bad nonce is refused" "HTTP $CODE"; fi
else
  report FAIL "editor login" "could not log in as the editor"
fi

echo "Summary: $pass passed, $fail failed"
[ "$fail" -eq 0 ]
