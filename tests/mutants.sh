#!/usr/bin/env bash
#
# Mutation sweep over the money path.
#
# Each guard below is disabled in a throwaway copy of the module, and the suites
# are run against it. A guard whose removal breaks NOTHING is either dead code or
# a hole in the tests, and either way the suite is not protecting it.
#
# This exists because the answer to "is this guard pinned?" was wrong when it was
# reasoned about rather than measured. One guard was described as redundant when
# in fact nothing asserted the behaviour it produced.
#
#   usage: tests/mutants.sh [path-to-php]

set -uo pipefail
cd "$(dirname "$0")/.."

PHP="${1:-php}"
SURVIVORS=0
BADMUTANT=0

# name | file | literal to replace | replacement
# Kept as exact literals rather than patterns so a mutant that no longer matches
# is reported loudly instead of silently testing nothing.
run_mutant() {
  local name="$1" file="$2" find="$3" replace="$4"
  local tmp
  tmp="$(mktemp -d)"
  cp -R . "$tmp/" 2>/dev/null

  if ! FIND="$find" REPLACE="$replace" python3 - "$tmp/$file" <<'PY'
import os, sys
path = sys.argv[1]
needle, replacement = os.environ['FIND'], os.environ['REPLACE']
src = open(path).read()
if src.count(needle) != 1:
    sys.stderr.write('needle matched %d times\n' % src.count(needle))
    sys.exit(2)
open(path, 'w').write(src.replace(needle, replacement, 1))
PY
  then
    printf '  BAD MUTANT   %s (the literal no longer matches - fix this script)\n' "$name"
    BADMUTANT=1
    rm -rf "$tmp"
    return
  fi

  if ! "$PHP" -l "$tmp/$file" >/dev/null 2>&1; then
    printf '  BAD MUTANT   %s (produced invalid PHP)\n' "$name"
    BADMUTANT=1
    rm -rf "$tmp"
    return
  fi

  local failures
  failures=$(
    { "$PHP" "$tmp/tests/run.php" 2>&1; "$PHP" "$tmp/tests/callback_test.php" 2>&1; } \
      | grep -cE '^  FAIL'
  )

  if [ "$failures" -gt 0 ]; then
    printf '  caught       %s (%s tests fail)\n' "$name" "$failures"
  else
    printf '  SURVIVED     %s - nothing tests this guard\n' "$name"
    SURVIVORS=1
  fi

  rm -rf "$tmp"
}

CB=modules/gateways/noholdpay/lib/Callback.php

echo
echo "Mutation sweep (each guard disabled in turn)"

run_mutant "credit-in-flight flag" "$CB" \
  'if ($this->creditInFlight) {' 'if (false) {'

run_mutant "WHMCS transaction duplicate check" "$CB" \
  'if (NoHoldPayStore::creditAlreadyRecorded(NoHoldPayCredit::transactionId($paymentId))) {' \
  'if (false) {'

run_mutant "applied_at sibling-event guard" "$CB" \
  "if (!empty(\$current['applied_at'])) {" 'if (false) {'

run_mutant "delivery already seen, before the lock" "$CB" \
  '// A read, not a claim. Nothing is written until an outcome is reached.
            if (NoHoldPayStore::eventSeen($deliveryId)) {' \
  'if (false) {'

run_mutant "invoice status gate" "$CB" \
  'if (!NoHoldPayInvoice::isCreditable($status)) {' 'if (false) {'

run_mutant "re-verification verdict gate" "$CB" \
  'if ($verdict !== NoHoldPayVerify::OK) {' 'if (false) {'

run_mutant "unusable delivery id refusal" "$CB" \
  'if ($deliveryId !== '"''"' && strlen($deliveryId) <= self::MAX_DELIVERY_ID_BYTES) {
            return;
        }' \
  'if (true) {
            return;
        }'

run_mutant "post-credit failure notification wrapper" "$CB" \
  '$this->quietly(function () use ($invoiceId, $paymentId, $decision, $context, $failures) {
                $this->notify(' \
  'call_user_func(function () use ($invoiceId, $paymentId, $decision, $context, $failures) {
                $this->notify('

echo
if [ "$BADMUTANT" -eq 1 ]; then
  echo "One or more mutants could not be applied. They tested nothing."
  exit 1
fi
if [ "$SURVIVORS" -eq 1 ]; then
  echo "One or more guards SURVIVED. Each is dead code or an untested behaviour."
  exit 1
fi
echo "Every guard is pinned by at least one test."
