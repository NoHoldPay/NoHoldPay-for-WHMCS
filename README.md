# NoHoldPay for WHMCS

Accept cryptocurrency on WHMCS invoices. Buyers pay an address derived from your
own wallet, so funds are yours the moment they land. There is no custody, no
payout step and no balance held on your behalf.

- Works on WHMCS 8.13 (LTS) and 9.0. Self-hosted only.
- PHP 7.4 or newer.
- One-time invoice payments. See [Recurring billing](#recurring-billing).

## Install

1. Copy the `modules/` directory into your WHMCS root, keeping the structure:

   ```
   modules/gateways/noholdpay.php
   modules/gateways/callback/noholdpay.php
   modules/gateways/noholdpay/
   ```

   Upload every file before activating. WHMCS decides what kind of module this is
   at activation time by looking at which functions it defines, and a partial
   upload makes it record the wrong kind permanently. If that happens, deactivate
   and reactivate after the upload finishes.

2. In WHMCS, go to Configuration, Apps and Integrations, Payment Gateways, and
   activate **NoHoldPay - Crypto Payments**.

3. Paste your API key. A `pk_test_` key runs against testnets and a `pk_live_`
   key against mainnet. The prefix decides the mode, so there is no separate test
   switch.

4. In the NoHoldPay dashboard, add a webhook endpoint pointing at:

   ```
   https://your-store.example.com/modules/gateways/callback/noholdpay.php
   ```

   Paste the signing secret it gives you into **Webhook Signing Secret**. Until
   that secret is set the pay button is not offered, because a confirmed payment
   could not be credited without it.

5. Place a test order, pay it on a testnet, and confirm the invoice flips to Paid.
   Then swap in a `pk_live_` key.

## Settings

| Setting | What it does |
|---|---|
| API Key | Decides live or test mode by its prefix. |
| Webhook Signing Secret | Proves a webhook really came from NoHoldPay. Required. |
| API Base URL | Leave alone unless you run a self-hosted NoHoldPay instance. |
| Webhook Time Tolerance | How far a webhook timestamp may differ from this server clock. Default 300 seconds, maximum 900. A value under 60 falls back to 300. |
| Accepted Coins | Optional `CHAIN:SYMBOL` list, for example `ETH:USDC,BTC:BTC`. Empty offers every coin your key allows. |
| Restrict To Accepted Coins | Makes the list above a hard limit rather than just the coin the checkout opens on. |
| Minimum Invoice Amount | Below this, the pay button is replaced with a notice. Every chain has a minimum invoice value. |
| Debug Logging | Extra detail in the gateway log. Secrets are never logged either way. |

## Things worth knowing before you go live

### Recurring billing

WHMCS generates a renewal invoice and emails the client. The client clicks Pay
Now and pays it. Crypto cannot be charged automatically, so this module never
attempts one, and WHMCS will not try either.

Because settlement takes minutes rather than seconds, give the payment window
room: raise Suspend Days and Termination Days, and keep Add Late Fee Days well
clear of the invoice due date. A late fee applied while a buyer is paying raises
the balance after they were quoted, and their payment then lands as a partial.

### Provisioning

WHMCS provisions a product on payment only when the invoice balance reaches zero
**and** the product's Automation Settings say "Automatically setup the product as
soon as the first payment is received". A partial payment provisions nothing.

### Currency conversion

If the gateway has WHMCS's "Convert To For Processing" setting filled in, this
module refuses to render a pay button and says so in the activity log. That
setting hands the gateway an amount in one currency while the invoice stays in
another, and there is no reliable way to reconcile the two. NoHoldPay accepts
your invoice currency directly, so clear the setting.

### Underpayments

If a buyer sends slightly less than invoiced, your NoHoldPay tolerance setting
decides whether it still counts as paid. That setting lives in the NoHoldPay
dashboard, not in WHMCS, and it governs when a WHMCS invoice closes.

If you manually accept a larger shortfall in the dashboard, this module
deliberately does **not** close the invoice. It records what happened and leaves
it to you, because marking an invoice paid in full for money you did not receive
would also trigger provisioning on it.

### Late payments

A customer can pay after the payment window has closed. If you accept such a
payment in the NoHoldPay dashboard, days or months later, WHMCS is told about it:

- An invoice that is still open is credited with the amount it was quoted, once.
- A Cancelled, Paid or Refunded invoice is left alone. The activity log names the
  payment and the amount, and you decide. WHMCS cancels overdue invoices by itself
  if "Enable Auto Cancellation" is on.
- If less arrived than was invoiced, the rule under Underpayments applies.

The message is signed with the webhook secret of the API key that created the
payment. If you move WHMCS to a new key, accept or settle old payments first.

### Overpayments

The invoice is credited for what it was owed and no more. The surplus stays in
your own wallet. It is never turned into WHMCS account credit, which a customer
could otherwise spend on real services.

### Refunds

This module has no refund button, on purpose. NoHoldPay never holds your funds,
so it cannot send them back on your behalf. Refund on-chain from your own wallet,
then record it in WHMCS with "Manual Refund Processed Externally".

### Blockchain reorganisations

Rarely, a confirmed payment can be undone on-chain. This module never reverses an
invoice by itself. It records a reversal where WHMCS supports one, writes a clear
entry to the activity log, and leaves the decision about any provisioned service
to you.

## Development

No composer, no build step, no dependencies.

```
php tests/run.php            # pure logic: money comparison, signatures, URLs, routing
php tests/callback_test.php  # the webhook handler, end to end against a stub WHMCS
bash tests/checks.sh         # static gates, each of which proves it can fail
bash tests/mutants.sh        # disables each money-path guard and checks a test notices
```

Run both suites on every PHP version you support, and run them twice on each:
once with bcmath and mbstring loaded and once without. Both are only
*recommended* WHMCS extensions, so the fallback paths are live code on real
installs.

```
php -d disable_functions=bccomp,mb_strcut tests/run.php
php -d disable_functions=bccomp,mb_strcut tests/callback_test.php
```

Nothing here needs WHMCS, a database or a network.

`tests/callback_test.php` runs the real handler against `tests/harness.php`, a
stub WHMCS with an in-memory database and per-operation fault injection. It
proves the handler's own control flow: which HTTP status each path answers, how
many times an invoice is credited, and what survives a storage failure at each
point. **It proves nothing about real WHMCS behaviour** - a stub can only confirm
the assumption baked into it. The open questions that need a real install are
listed at the top of `tests/harness.php`.

`tests/checks.sh` self-verifies. Every gate is run a second time against a
planted violation and reported BROKEN if it fails to notice. That is not
paranoia: an earlier version of that script reported all-clear while a planted em
dash and a planted full-balance sentinel both sat in the module, because one
regex needed UTF-8 mode and the other could not span lines.

`tests/mutants.sh` applies the same idea to the code. It disables each guard on
the money path in a throwaway copy and checks that at least one test notices. A
guard nothing notices the loss of is either dead code or an untested behaviour,
and both are worth knowing about. Two were found that way: the pre-lock duplicate
check, whose value is the API round trip it saves rather than correctness, and
the post-credit failure notification, whose value is the accuracy of what the
merchant is told. Neither was covered until the sweep pointed at them.

## Support

- Documentation: https://docs.noholdpay.com
- Issues: https://github.com/NoHoldPay/NoHoldPay-for-WHMCS/issues

## Licence

GPL-2.0-or-later, matching the NoHoldPay plugins for WooCommerce and OpenCart.
