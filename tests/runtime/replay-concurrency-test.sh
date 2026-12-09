#!/usr/bin/env bash
# Concurrent replay check for the signed missed-call webhook (issue #52).
# Sends N identical, validly signed requests at the same moment. Exactly one must be accepted (2xx without a
# replayed flag). Every other must be answered as a replay: HTTP 200 with "replayed":true and nothing written
# (issue #188 contract, the same answer as the other signed endpoints). Run on the disposable test site only.
#   B=http://localhost:8080 SECRET=<inbound secret shown once in settings> N=8 ./replay-concurrency-test.sh
# The test site must run with several workers, e.g. PHP_CLI_SERVER_WORKERS=8 php -S localhost:8080 -t <wp>.
# PHP's built-in server defaults to one worker, which serialises requests and hides the race.
B="${B:-http://localhost:8080}"
N="${N:-8}"
if [ -z "${SECRET:-}" ]; then echo "Set SECRET to the inbound secret from the test site."; exit 2; fi

# A unique body per run: the claim is keyed by signature, so a repeat of an earlier run's body would be refused as a replay.
BODY="{\"event\":\"missed\",\"from\":\"+61400000000\",\"run\":\"$(date +%s%N)\"}"
TS="$(date +%s)"
SIG="sha256=$(printf '%s.%s' "$TS" "$BODY" | openssl dgst -sha256 -hmac "$SECRET" | awk '{print $NF}')"
DIR="$(mktemp -d)"

for i in $(seq 1 "$N"); do
  ( curl -s -w '\n%{http_code}' -X POST \
      -H 'Content-Type: application/json' \
      -H "X-TZFD-Timestamp: $TS" \
      -H "X-TZFD-Signature: $SIG" \
      -d "$BODY" "$B/?rest_route=/titan-zero-front-desk/v1/missed-call" > "$DIR/$i" ) &
done
wait

accepted=0; refused=0; other=0
for i in $(seq 1 "$N"); do
  code="$(tail -n1 "$DIR/$i")"
  json="$(head -n -1 "$DIR/$i")"
  case "$code" in
    200) if [[ "$json" == *'"replayed":true'* ]]; then refused=$((refused+1)); else accepted=$((accepted+1)); fi ;;
    *) other=$((other+1)) ;;
  esac
done
rm -rf "$DIR"

echo "accepted=$accepted replayed_200=$refused other=$other (expected accepted=1 replayed_200=$((N-1)))"
if [ "$accepted" -eq 1 ] && [ "$refused" -eq $((N-1)) ] && [ "$other" -eq 0 ]; then
  echo "PASS concurrent identical signed requests: one accepted"
  exit 0
fi
echo "FAIL concurrent identical signed requests"
exit 1
