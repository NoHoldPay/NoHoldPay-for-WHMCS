#!/usr/bin/env bash
#
# Build the distributable archive.
#
# The zip root is exactly modules/, so the whole install instruction is "extract
# this into your WHMCS root". WHMCS 9 has no install-from-zip flow, so a merchant
# is uploading these files by hand and a layout they can drop in one place is the
# difference between a working install and a support ticket.
set -euo pipefail
cd "$(dirname "$0")"

VERSION="$(grep -oE "NOHOLDPAY_VERSION', '[^']+" modules/gateways/noholdpay.php | cut -d"'" -f3)"
OUT="noholdpay-whmcs-${VERSION}.zip"

rm -f "$OUT"
zip -r -q "$OUT" modules \
  -x '*.DS_Store' -x '__MACOSX/*'

echo "$OUT"
unzip -l "$OUT" | tail -n +4 | head -20
