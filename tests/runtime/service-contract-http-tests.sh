#!/usr/bin/env bash
# HTTP checks for the hosted-service contract route (issue #285). Posts signed contract v1 envelopes to the
# disposable test site. Env: B (base URL), KEY (contract key stored by the runner), TENANT (site company id),
# plus the scopes the runner granted: read_settings, read_services, read_locations, read_bookings and read_reports. Nothing here calls a live hosted service.
# REST is called as ?rest_route= because pretty permalinks are not routed on the test server.
set -u
B="${B:-${TZFD_RT_URL:-}}"
if [ -z "$B" ] || [ -z "${KEY:-}" ] || [ -z "${TENANT:-}" ]; then
  echo "FAIL contract-http -- B, KEY and TENANT must be set (the runner provisions them)" >&2
  exit 2
fi
HERE="$(cd "$(dirname "$0")" && pwd)"
ROUTE="$B/?rest_route=/titan-zero-front-desk/v1/service-contract"
pass=0; fail=0
nonce() { head -c 18 /dev/urandom | base64 | tr -dc 'A-Za-z0-9' | head -c 24; }
sign()  { php "$HERE/service-contract-sign.php" "$@"; }
# post BODY -> sets CODE and RESP
post() {
  RESP="$(printf '%s' "$1" | curl -s -o - -w '\n%{http_code}' --max-time 20 -H 'Content-Type: application/json' --data-binary @- "$ROUTE")"
  CODE="$(printf '%s' "$RESP" | tail -n1)"
  RESP="$(printf '%s' "$RESP" | sed '$d')"
}
check() { # name, expected code, must-contain (or ''), body
  local name="$1" want="$2" needle="$3" body="$4"
  post "$body"
  if [[ ! "$CODE" =~ ^[1-5][0-9][0-9]$ ]]; then echo "FAIL $name -- no HTTP response"; fail=$((fail+1)); return; fi
  if [ "$CODE" != "$want" ]; then echo "FAIL $name -- HTTP $CODE, expected $want: $RESP"; fail=$((fail+1)); return; fi
  if [ -n "$needle" ] && [[ "$RESP" != *"$needle"* ]]; then echo "FAIL $name -- body lacks '$needle': $RESP"; fail=$((fail+1)); return; fi
  echo "PASS $name -- HTTP $CODE"; pass=$((pass+1))
}

N1="$(nonce)"; GOOD="$(sign "$KEY" capability.check "$TENANT" "$N1")"
RESP="$(printf 'not json' | curl -s -o - -w '\n%{http_code}' --max-time 20 -H 'Content-Type: text/plain' --data-binary @- "$ROUTE")"
CODE="$(printf '%s' "$RESP" | tail -n1)"; RESP="$(printf '%s' "$RESP" | sed '$d')"
if [ "$CODE" = "400" ] && [[ "$RESP" == *'"code":"json_invalid"'* ]]; then echo "PASS malformed body refused -- HTTP $CODE"; pass=$((pass+1)); else echo "FAIL malformed body refused -- HTTP $CODE: $RESP"; fail=$((fail+1)); fi
check "valid signed capability.check allowed" 200 '"allowed":true' "$GOOD"
check "same signed envelope replayed refused" 409 'replay' "$GOOD"
check "tampered payload refused" 401 'signature_invalid' "$(sign "$KEY" capability.check "$TENANT" "$(nonce)" tamper)"
check "wrong key refused" 401 'signature_invalid' "$(sign "$KEY" capability.check "$TENANT" "$(nonce)" badkey)"
check "other tenant refused" 403 'tenant_mismatch' "$(sign "$KEY" capability.check "$((TENANT + 1))" "$(nonce)")"
check "unscoped read refused" 403 'scope_missing' "$(sign "$KEY" staff.list "$TENANT" "$(nonce)")"
check "write refused without its scope" 403 'scope_missing' "$(sign "$KEY" booking.create "$TENANT" "$(nonce)")"
check "unknown operation refused" 400 'unknown_operation' "$(sign "$KEY" booking.delete_all "$TENANT" "$(nonce)")"
check "allowed but unimplemented operation answers 501" 501 'operation_not_implemented' "$(sign "$KEY" settings.get "$TENANT" "$(nonce)")"
# booking.list, booking.get and report.summary (issue #458). Payloads are passed through PAYLOAD_JSON to the signer.
WEEK='{"from":"2026-12-01","to":"2026-12-07"}'
check "booking list answers with appointments" 200 '"bookings":' "$(PAYLOAD_JSON="$WEEK" sign "$KEY" booking.list "$TENANT" "$(nonce)")"
check "booking list with a bad date refused" 400 'invalid_date_range' "$(PAYLOAD_JSON='{"from":"2026-02-30","to":"2026-03-01"}' sign "$KEY" booking.list "$TENANT" "$(nonce)")"
check "booking list without a range refused" 400 'payload_invalid' "$(PAYLOAD_JSON='{"limit":5}' sign "$KEY" booking.list "$TENANT" "$(nonce)")"
check "booking list over 31 days refused" 400 'range_too_long' "$(PAYLOAD_JSON='{"from":"2026-01-01","to":"2026-12-31"}' sign "$KEY" booking.list "$TENANT" "$(nonce)")"
check "booking list with a bad limit refused" 400 'payload_invalid' "$(PAYLOAD_JSON='{"from":"2026-12-01","to":"2026-12-07","limit":500}' sign "$KEY" booking.list "$TENANT" "$(nonce)")"
check "booking get of an unknown id answers 404" 404 'booking_not_found' "$(PAYLOAD_JSON='{"booking_id":999999999}' sign "$KEY" booking.get "$TENANT" "$(nonce)")"
check "booking get with a non-integer id refused" 400 'payload_invalid' "$(PAYLOAD_JSON='{"booking_id":"1 OR 1=1"}' sign "$KEY" booking.get "$TENANT" "$(nonce)")"
check "report summary answers with totals" 200 '"totals":' "$(PAYLOAD_JSON="$WEEK" sign "$KEY" report.summary "$TENANT" "$(nonce)")"
check "report summary over 366 days refused" 400 'range_too_long' "$(PAYLOAD_JSON='{"from":"2025-01-01","to":"2026-12-31"}' sign "$KEY" report.summary "$TENANT" "$(nonce)")"
check "booking list of another tenant refused" 403 'tenant_mismatch' "$(PAYLOAD_JSON="$WEEK" sign "$KEY" booking.list "$((TENANT + 1))" "$(nonce)")"
check "unscoped staff list still refused" 403 'scope_missing' "$(sign "$KEY" staff.list "$TENANT" "$(nonce)")"
check "service catalogue read answers with services" 200 '"services":' "$(sign "$KEY" service.catalogue.list "$TENANT" "$(nonce)")"
check "locations read answers with locations" 200 '"locations":' "$(sign "$KEY" locations.list "$TENANT" "$(nonce)")"
check "scoped read of another tenant refused" 403 'tenant_mismatch' "$(sign "$KEY" locations.list "$((TENANT + 1))" "$(nonce)")"
check "stale timestamp refused" 400 'timestamp_outside_window' "$(KEY="$KEY" php -r '
  define("ABSPATH", "/"); require $argv[1];
  $e = array("v"=>"1.0.0","op"=>"capability.check","tenant_id"=>(int)$argv[2],"ts"=>time()-3600,"nonce"=>$argv[3],"payload"=>array());
  $e["sig"] = TZFD_Service_Contract::sign($e, getenv("KEY")); echo json_encode($e);' "$HERE/../../titan-zero-trades-front-desk/includes/class-tzfd-service-contract.php" "$TENANT" "$(nonce)")"

echo "Summary: $pass passed, $fail failed"
[ "$fail" -eq 0 ]
