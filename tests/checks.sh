#!/usr/bin/env bash
#
# Static gates.
#
# Every gate here is SELF-VERIFIED: after checking the real module it is run
# again against a fixture that deliberately violates it, and a gate that fails to
# notice is reported as broken. That is not belt and braces. An earlier version of
# this script passed cleanly while a planted em dash and a planted full-balance
# sentinel both sat in the module, because one regex needed UTF-8 mode and the
# other could not span lines. A gate that cannot fail is worse than no gate: it
# reports safety it never checked.
#
#   usage: tests/checks.sh [path-to-php ...]

set -uo pipefail
cd "$(dirname "$0")/.."

FAILED=0
BROKEN=0
note() { printf '  %s\n' "$1"; }
fail() { printf '  FAIL %s\n' "$1"; FAILED=1; }
pass() { printf '  ok   %s\n' "$1"; }

PHP_FILES=()
while IFS= read -r found; do
  PHP_FILES+=("$found")
done < <(find modules tests -name '*.php' -type f | sort)

# ---------------------------------------------------------------------------
# Gate bodies. Each takes a directory and returns 0 when CLEAN, 1 when it finds a
# violation, so the same function can be pointed at the module and at a fixture.
# ---------------------------------------------------------------------------

gate_non_ascii() {
  # Module source is ASCII only. Buyer-facing copy carrying an em dash, curly
  # quote or ellipsis reads as machine-generated, and trust is the product here.
  # Any byte above 0x7F is a violation, which needs no UTF-8 regex support and so
  # behaves identically on BSD and GNU grep.
  ! LC_ALL=C grep -rlq '[^ -~	]' --include='*.php' "$1" 2>/dev/null
}

gate_full_balance_sentinel() {
  # WHMCS reads an empty amount as "full balance due", resolved at call time, so a
  # late fee added after the buyer was quoted would close the invoice for more
  # than they paid. The real call spans several lines, so this reads whole files
  # rather than lines.
  #
  # perl exits 1 on a match, which is already this file's convention for "found a
  # violation", so its status is used directly. Negating it - as an earlier
  # version did - reported every violation as clean.
  local file
  while IFS= read -r file; do
    perl -0777 -ne 'exit 1 if /addInvoicePayment\s*\([^;]*?,\s*(?:""|'"''"'|0)\s*,/s' "$file" || return 1
  done < <(find "$1" -name '*.php' -type f 2>/dev/null)

  return 0
}

gate_forbidden_functions() {
  # _capture is what makes WHMCS classify the module as a merchant gateway at
  # activation, enable Attempt Capture, and mail customers a payment-failed notice
  # every renewal. Crypto cannot be auto-charged. _refund would report success for
  # money the platform cannot move. _cancelSubscription would make WHMCS forget
  # another provider's agreement id. _config_validate is undocumented for gateways.
  ! grep -rEq 'function +noholdpay_(capture|refund|cancelSubscription|config_validate) *\(' "$1" 2>/dev/null
}

gate_php8_only_syntax() {
  # WHMCS 8.13 supports PHP 7.2 onward, so live installs really do run PHP 7.x,
  # where an 8-only construct is a blank payment-gateways page.
  ! grep -rEq '(\?->|\breadonly +\$|\benum +[A-Z]|\bmatch *\(|\bstr_contains *\(|\bstr_starts_with *\(|\bstr_ends_with *\()' \
    --include='*.php' "$1" 2>/dev/null
}

gate_narrow_catch() {
  # A TypeError raised inside an ionCube-encoded WHMCS helper is an Error, not an
  # Exception, so catching only Exception would skip a lock release and leave no log.
  ! grep -rq 'catch (\\Exception' --include='*.php' "$1" 2>/dev/null
}

gate_params_in_log() {
  # The gateway params array carries the DECRYPTED api key and webhook secret, and
  # the gateway log is readable by any admin and survives in backups. WHMCS's own
  # sample callback logs the whole request array, which is exactly how that leaks.
  ! grep -rEq 'log(Transaction|Activity) *\([^)]*\$(gatewayParams|params)\b' --include='*.php' "$1" 2>/dev/null
}

gate_hardcoded_checkout_host() {
  # The platform derives the checkout host from its own configuration and the docs
  # show more than one, so a reconstructed URL eventually 404s a buyer mid-payment.
  ! grep -rEq '(checkout|pay)\.noholdpay\.com' --include='*.php' "$1" 2>/dev/null
}

gate_composite_primary_key() {
  # A composite key over the invoice id plus a 191-char payment id is 768 bytes
  # under utf8mb4, one past the 767-byte limit older InnoDB row formats enforce.
  ! grep -rq 'primary(array(' --include='*.php' "$1" 2>/dev/null
}

# ---------------------------------------------------------------------------
# Fixtures that MUST trip each gate.
# ---------------------------------------------------------------------------

make_fixture() {
  local dir="$1" gate="$2"
  mkdir -p "$dir"
  case "$gate" in
    gate_non_ascii)            printf '<?php\n// an em dash \xE2\x80\x94 here\n' > "$dir/x.php" ;;
    gate_full_balance_sentinel)
      printf '<?php\naddInvoicePayment(\n    $id,\n    $t,\n    "",\n    "0.00",\n    $g\n);\n' > "$dir/x.php" ;;
    gate_forbidden_functions)  printf '<?php\nfunction noholdpay_capture($p) { return array(); }\n' > "$dir/x.php" ;;
    gate_php8_only_syntax)     printf '<?php\n$x = str_contains("a", "b");\n' > "$dir/x.php" ;;
    gate_narrow_catch)         printf '<?php\ntry { f(); } catch (\\Exception $e) {}\n' > "$dir/x.php" ;;
    gate_params_in_log)        printf '<?php\nlogTransaction($m, $gatewayParams, "x");\n' > "$dir/x.php" ;;
    gate_hardcoded_checkout_host) printf '<?php\n$u = "https://checkout.noholdpay.com/x";\n' > "$dir/x.php" ;;
    gate_composite_primary_key)   printf '<?php\n$table->primary(array("a", "b"));\n' > "$dir/x.php" ;;
  esac
}

run_gate() {
  local gate="$1" label="$2"

  # 1. Does the real module pass?
  if "$gate" modules; then
    local clean=1
  else
    local clean=0
  fi

  # 2. Would the gate NOTICE a violation? If not, its verdict above is worthless.
  local fixture
  fixture="$(mktemp -d)"
  make_fixture "$fixture" "$gate"
  if "$gate" "$fixture"; then
    printf '  BROKEN GATE  %s (it did not detect a planted violation)\n' "$label"
    BROKEN=1
    FAILED=1
    rm -rf "$fixture"
    return
  fi
  rm -rf "$fixture"

  if [ "$clean" -eq 1 ]; then
    pass "$label"
  else
    fail "$label"
    "$gate" modules >/dev/null 2>&1 || true
  fi
}

# ---------------------------------------------------------------------------
echo
echo "Syntax"
for php in "${@:-php}"; do
  command -v "$php" >/dev/null 2>&1 || [ -x "$php" ] || { note "skipping missing interpreter $php"; continue; }
  version="$("$php" -r 'echo PHP_VERSION;' 2>/dev/null)"
  errors=0
  for f in "${PHP_FILES[@]}"; do
    if ! "$php" -l "$f" >/dev/null 2>&1; then
      fail "syntax error on PHP $version in $f"
      "$php" -l "$f" 2>&1 | sed 's/^/       /'
      errors=1
    fi
  done
  [ "$errors" -eq 0 ] && pass "PHP $version parses all ${#PHP_FILES[@]} files"
done

echo
echo "Self-verified gates"
run_gate gate_non_ascii              "module source is ASCII only"
run_gate gate_full_balance_sentinel  "addInvoicePayment is never given the full-balance sentinel"
run_gate gate_forbidden_functions    "no _capture, _refund, _cancelSubscription or _config_validate"
run_gate gate_php8_only_syntax       "no PHP 8-only syntax"
run_gate gate_narrow_catch           "error handling covers Throwable, not just Exception"
run_gate gate_params_in_log          "the gateway params array never reaches a log"
run_gate gate_hardcoded_checkout_host "no hardcoded checkout hostname"
run_gate gate_composite_primary_key  "no composite primary key on a wide string column"

echo
echo "Dependencies"
if [ -f composer.json ] || [ -d vendor ]; then
  # WHMCS core already autoloads its own Guzzle. A module that bundles a second
  # copy loses a class-binding race at runtime, fatally, inside the daily cron.
  fail "a composer dependency tree is present and must not be"
else
  pass "no third-party dependencies"
fi

echo
if [ "$BROKEN" -eq 1 ]; then
  echo "One or more GATES ARE BROKEN. Their verdicts above mean nothing until fixed."
elif [ "$FAILED" -eq 0 ]; then
  echo "All checks passed, and every gate proved it can fail."
else
  echo "One or more checks FAILED."
fi
exit "$FAILED"
