<?php
/**
 * Everything the invoice page renders, and the payment resolution behind it.
 *
 * The whole file is one rule: a plain render costs nothing, and a payment is
 * created only when the buyer has actually asked to pay in crypto.
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

class NoHoldPayCheckout
{
    /** Marks the render on which the buyer has asked for a payment. */
    const MARKER = 'nhppay';

    /**
     * A payment stays revivable for a late-grace window after it expires, so the
     * stored row is not eligible for replacement the instant its clock runs out.
     * Minting inside that window would give one invoice two simultaneously
     * payable addresses.
     *
     * The window is per-chain and tunable on the platform side, and no endpoint
     * exposes it, so a conservative fixed value is used rather than a guess that
     * could be too short.
     */
    const GRACE_SECONDS = 43200;

    public static function render(array $params)
    {
        $invoiceId = isset($params['invoiceid']) ? (int) $params['invoiceid'] : 0;
        if ($invoiceId <= 0) {
            return self::notice('This invoice cannot be paid with crypto right now. Please choose another payment method.');
        }

        // The buyer has to have asked before anything is written or logged. This
        // function runs on every view of an unpaid invoice, so a diagnostic here
        // would fill the activity log with one line per page load.
        $intent = self::markerPresent();

        $blocker = self::configBlocker($params, $intent);
        if ($blocker !== '') {
            return self::notice($blocker);
        }

        $quote = self::quote($params);
        if ($quote === null) {
            return self::notice('We could not work out the amount to charge for this invoice. Please choose another payment method.');
        }

        $minimum = isset($params['nhpMinInvoice']) ? NoHoldPayMoney::toAmountString($params['nhpMinInvoice']) : null;
        if ($minimum !== null && NoHoldPayMoney::cmp($quote['amount'], $minimum) === -1) {
            return self::notice(
                'Crypto payment is not available for an amount this small. Please choose another payment method.'
            );
        }

        if (!$intent) {
            return self::startButton($params, $invoiceId, $quote);
        }

        // Only now, on the render that is actually going to write something.
        if (!NoHoldPaySchema::assertCurrent()) {
            self::log($params, 'Invoice ' . $invoiceId . ': the module tables could not be created or verified.', true);

            return self::notice('We could not start the crypto checkout. Please try again or choose another payment method.');
        }

        try {
            return self::resolveAndRender($params, $invoiceId, $quote);
        } catch (NoHoldPayStoreException $e) {
            self::log($params, 'Invoice ' . $invoiceId . ': storage was unavailable: ' . $e->getMessage(), true);

            return self::notice('We could not start the crypto checkout. Please try again in a moment.');
        }
    }

    // -----------------------------------------------------------------------
    // Amount authority
    // -----------------------------------------------------------------------

    /**
     * The single source for what to charge, carried with the currency it is
     * denominated in. The two are returned together and are never separated.
     *
     * WHMCS has a per-gateway "convert to for processing" setting. When it is on,
     * the amount and currency handed to a gateway arrive already converted into
     * the gateway's currency while the invoice itself stays in the client's, and
     * the invoice-currency figure is only available through an undocumented key.
     * There is also no documented way to read an invoice's own currency back on
     * current WHMCS, so the two figures cannot be reconciled with confidence.
     *
     * Rather than guess, this refuses to operate while conversion is active. Any
     * numeric comparison between the two figures would pick a winner by exchange
     * rate rather than by correctness, which on a non-refundable rail can
     * undercharge by orders of magnitude.
     */
    private static function quote(array $params)
    {
        $amount = isset($params['amount']) ? NoHoldPayMoney::toAmountString($params['amount']) : null;
        if ($amount === null) {
            return null;
        }

        $currency = isset($params['currency']) && is_scalar($params['currency'])
            ? strtoupper(trim((string) $params['currency']))
            : '';
        if (!preg_match('/^[A-Z]{3}$/', $currency)) {
            return null;
        }

        return array('amount' => $amount, 'currency' => $currency);
    }

    /**
     * A configuration fault the buyer must not be walked into, as one plain
     * sentence, or '' when there is nothing wrong.
     */
    private static function configBlocker(array $params, $log = false)
    {
        $unavailable = 'Crypto payment is not available on this store yet. Please choose another payment method.';

        if (NoHoldPayApi::apiKey($params) === '') {
            if ($log) {
                self::log($params, 'No API key is configured, so no crypto payment can be created.', true);
            }

            return $unavailable;
        }

        if (empty($params['nhpWebhookSecret'])) {
            if ($log) {
                self::log($params, 'No webhook signing secret is configured. Without it a confirmed payment '
                    . 'could never be credited, so the checkout is not offered.', true);
            }

            return $unavailable;
        }

        if (self::conversionActive($params)) {
            if ($log) {
                self::log($params, 'The gateway has "convert to for processing" set, so the amount and the '
                    . 'invoice are in different currencies. NoHoldPay accepts the invoice currency directly. '
                    . 'Clear that setting on the gateway configuration screen.', true);
            }

            return $unavailable;
        }

        return '';
    }

    /**
     * Is a currency conversion sitting between the invoice and this gateway?
     *
     * Two independent signals, because the setting is only one way it can happen.
     * With conversion off the invoice-currency figure and the figure handed to the
     * gateway are the same number, so a divergence proves a conversion regardless
     * of which setting produced it.
     */
    private static function conversionActive(array $params)
    {
        if (!empty($params['convertto'])) {
            return true;
        }

        if (isset($params['basecurrencyamount'], $params['amount'])) {
            $base  = NoHoldPayMoney::toAmountString($params['basecurrencyamount']);
            $given = NoHoldPayMoney::toAmountString($params['amount']);
            if ($base !== null && $given !== null && NoHoldPayMoney::cmp($base, $given) !== 0) {
                return true;
            }
        }

        return false;
    }

    // -----------------------------------------------------------------------
    // Rendering
    // -----------------------------------------------------------------------

    private static function markerPresent()
    {
        // is_scalar guards the array form: viewinvoice.php?nhppay[]=1 would
        // otherwise raise an array-to-string conversion warning, and a warning
        // printed into the invoice page is visible to the buyer.
        return isset($_GET[self::MARKER])
            && is_scalar($_GET[self::MARKER])
            && (string) $_GET[self::MARKER] === '1';
    }

    private static function startButton(array $params, $invoiceId, array $quote)
    {
        $systemUrl = isset($params['systemurl']) ? rtrim((string) $params['systemurl'], '/') : '';
        $href      = $systemUrl . '/viewinvoice.php?id=' . $invoiceId . '&' . self::MARKER . '=1';

        return self::anchor($href, 'Pay with crypto')
            . self::caption(
                'You will be taken to a secure crypto checkout to pay invoice ' . $invoiceId
                . ' (' . $quote['amount'] . ' ' . $quote['currency'] . ').'
            );
    }

    private static function resolveAndRender(array $params, $invoiceId, array $quote)
    {
        $resolved = self::resolvePayment($params, $invoiceId, $quote);

        if (isset($resolved['error'])) {
            return self::notice($resolved['error']);
        }

        return self::anchor($resolved['checkout_url'], 'Continue to crypto checkout')
            . self::caption(
                'Paying invoice ' . $invoiceId . ' (' . $quote['amount'] . ' ' . $quote['currency'] . ').'
                . ' The amount in crypto is locked on the checkout page.'
            );
    }

    /**
     * The invoice page renders module output raw, with no escaping and no content
     * security policy, so everything is escaped here.
     *
     * The scheme is checked as well as escaped. Escaping alone makes a
     * javascript: href harmless to the markup but perfectly functional when
     * clicked, and the destination is a value that arrives over the network.
     */
    private static function anchor($href, $label)
    {
        if (!NoHoldPayUrl::isHttpUrl($href)) {
            return self::notice('We could not start the crypto checkout. Please try again or choose another payment method.');
        }

        return '<a href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '"'
            . ' class="btn btn-primary btn-lg" rel="nofollow noopener">'
            . htmlspecialchars($label, ENT_QUOTES, 'UTF-8')
            . '</a>';
    }

    private static function caption($text)
    {
        return '<p class="noholdpay-caption" style="margin-top:10px;font-size:13px;">'
            . htmlspecialchars($text, ENT_QUOTES, 'UTF-8')
            . '</p>';
    }

    private static function notice($text)
    {
        return '<p class="noholdpay-notice">' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</p>';
    }

    // -----------------------------------------------------------------------
    // Payment resolution
    // -----------------------------------------------------------------------

    private static function resolvePayment(array $params, $invoiceId, array $quote)
    {
        $mode     = NoHoldPayApi::mode($params);
        $existing = NoHoldPayStore::latestForInvoice($invoiceId);

        if ($existing !== null && self::isReusable($existing, $quote, $mode)) {
            return array('checkout_url' => (string) $existing['checkout_url']);
        }

        // Counted as ATTEMPTS, not stored rows. A create that fails stores
        // nothing, so a row count would leave this path unbounded against a
        // crawler walking invoice URLs with the marker attached - and every
        // attempt costs an API call and holds platform credit.
        if (NoHoldPayStore::mintAttempts($invoiceId) >= NoHoldPayStore::MAX_MINTS_PER_INVOICE) {
            self::log($params, 'Invoice ' . $invoiceId . ' has reached the crypto checkout limit of '
                . NoHoldPayStore::MAX_MINTS_PER_INVOICE . ' attempts.', true);

            return array('error' => 'This invoice cannot start another crypto checkout right now. Please contact us so we can help you pay it.');
        }

        NoHoldPayStore::recordMintAttempt($invoiceId);

        return self::createPayment($params, $invoiceId, $quote, $mode);
    }

    private static function isReusable(array $row, array $quote, $mode)
    {
        // Already settled. Handing this back would send the buyer to a checkout
        // for an invoice that has been paid.
        if (!empty($row['applied_at'])) {
            return false;
        }
        if (NoHoldPayStore::isTerminalStatus(isset($row['status']) ? $row['status'] : '')) {
            return false;
        }
        if (empty($row['checkout_url'])) {
            return false;
        }
        if ((string) $row['mode'] !== (string) $mode) {
            return false;
        }
        if (strcasecmp((string) $row['quoted_currency'], $quote['currency']) !== 0) {
            return false;
        }
        if (NoHoldPayMoney::cmp((string) $row['quoted_amount'], $quote['amount']) !== 0) {
            return false;
        }

        if (!empty($row['expires_at'])) {
            $expires = strtotime((string) $row['expires_at'] . ' UTC');
            if ($expires !== false && time() > ($expires + self::GRACE_SECONDS)) {
                return false;
            }
        }

        return true;
    }

    private static function createPayment(array $params, $invoiceId, array $quote, $mode)
    {
        $attempt = NoHoldPayStore::mintAttempts($invoiceId);
        $payload = self::buildPayload($params, $invoiceId, $quote, self::orderId($invoiceId, $attempt - 1));

        $result = NoHoldPayApi::createPayment($params, $payload);

        if (!$result['ok'] && $result['code'] === 'ORDER_ID_CONFLICT') {
            $recovered = self::recoverConflict($params, $invoiceId, $quote, $mode);
            if ($recovered !== null) {
                return array('checkout_url' => $recovered);
            }

            $payload['order_id'] = self::orderId($invoiceId, $attempt);
            $result              = NoHoldPayApi::createPayment($params, $payload);
        }

        // The public-host check is a subset of the platform's, which also resolves
        // DNS. A store on a domain that only resolves publicly from outside its
        // own network passes locally and is still refused upstream, so the
        // redirect URLs are dropped and the call is retried once. The payment
        // still works, only the automatic return to the store is lost.
        if (!$result['ok'] && self::looksLikeUrlRejection($result)
            && (isset($payload['success_url']) || isset($payload['cancel_url']))) {
            unset($payload['success_url'], $payload['cancel_url']);
            self::log($params, 'Invoice ' . $invoiceId . ': the store URL was refused, retrying without the return links.', true);
            $result = NoHoldPayApi::createPayment($params, $payload);
        }

        if (!$result['ok'] || empty($result['data']['checkout_url']) || empty($result['data']['id'])) {
            self::log($params, 'Invoice ' . $invoiceId . ': could not create a crypto payment. '
                . $result['code'] . ' ' . $result['message'], true);

            return array('error' => self::buyerErrorFor($result['code']));
        }

        $payment = $result['data'];

        // Without the stored row the webhook cannot prove this payment belongs to
        // this store, and would refuse to credit it. Sending the buyer to a
        // checkout that can never settle is worse than asking them to try again,
        // so a storage failure is surfaced rather than swallowed.
        NoHoldPayStore::insertPayment(array(
            'whmcs_invoice_id' => $invoiceId,
            'payment_id'       => (string) $payment['id'],
            'order_id'         => (string) $payload['order_id'],
            'quoted_amount'    => $quote['amount'],
            'quoted_currency'  => $quote['currency'],
            'mode'             => $mode,
            'checkout_url'     => (string) $payment['checkout_url'],
            'status'           => isset($payment['status']) ? (string) $payment['status'] : '',
            'expires_at'       => self::toDateTime(isset($payment['expires_at']) ? $payment['expires_at'] : null),
            'applied_at'       => null,
            'applied_amount'   => null,
            'date_added'       => gmdate('Y-m-d H:i:s'),
        ));

        return array('checkout_url' => (string) $payment['checkout_url']);
    }

    private static function buildPayload(array $params, $invoiceId, array $quote, $orderId)
    {
        $company = isset($params['companyname']) ? (string) $params['companyname'] : '';

        $payload = array(
            'fiat_amount'   => $quote['amount'],
            'fiat_currency' => $quote['currency'],
            'order_id'      => $orderId,
            'description'   => NoHoldPayApi::capBytes(
                trim('Invoice ' . $invoiceId . ' at ' . $company),
                NoHoldPayApi::DESCRIPTION_MAX_BYTES
            ),
        );

        if (!empty($params['clientdetails']['email']) && is_scalar($params['clientdetails']['email'])) {
            $payload['customer_email'] = (string) $params['clientdetails']['email'];
        }

        $buyerIp = NoHoldPayUrl::buyerIp();
        if ($buyerIp !== '') {
            $payload['customer_ip'] = $buyerIp;
        }

        $tokens = self::acceptedTokens($params);
        if ($tokens) {
            $payload['accepted_tokens'] = $tokens;
            // The platform rejects the restriction flag outright when the list is
            // empty, so it is only ever sent alongside a non-empty list.
            if (!empty($params['nhpRestrictToAccepted'])) {
                $payload['restrict_to_accepted'] = true;
            }
        }

        $systemUrl = isset($params['systemurl']) ? rtrim((string) $params['systemurl'], '/') : '';
        if ($systemUrl !== '') {
            $success = $systemUrl . '/viewinvoice.php?id=' . $invoiceId . '&paymentsuccess=true';
            $cancel  = $systemUrl . '/viewinvoice.php?id=' . $invoiceId;
            if (NoHoldPayUrl::isPublic($success)) {
                $payload['success_url'] = $success;
                $payload['cancel_url']  = $cancel;
            } else {
                self::log($params, 'Invoice ' . $invoiceId . ': the store address is not publicly reachable, '
                    . 'so the automatic return to the store was left out. The payment itself is unaffected.', true);
            }
        }

        return $payload;
    }

    private static function acceptedTokens(array $params)
    {
        $raw = isset($params['nhpAcceptedTokens']) && is_scalar($params['nhpAcceptedTokens'])
            ? trim((string) $params['nhpAcceptedTokens'])
            : '';
        if ($raw === '') {
            return array();
        }

        $tokens = array();
        foreach (explode(',', $raw) as $token) {
            $token = strtoupper(trim($token));
            if ($token !== '' && preg_match('/^[A-Z0-9_]{1,32}:[A-Z0-9_]{1,32}$/', $token)) {
                $tokens[] = $token;
            }
        }

        return array_values(array_unique($tokens));
    }

    /**
     * The order reference sent to the platform.
     *
     * It carries a per-install token because the invoice id alone is not unique
     * across installs. Two WHMCS stores sharing one API key both number an
     * invoice 42, so an invoice-only reference would let one store's conflict
     * recovery adopt the other store's payment - defeating the ownership property
     * the stored row exists to provide.
     */
    private static function orderId($invoiceId, $suffix)
    {
        $base = 'whmcs-' . self::installToken() . '-' . (int) $invoiceId;

        return ($suffix <= 0) ? $base : $base . '-' . (int) $suffix;
    }

    private static function installToken()
    {
        $token = (string) NoHoldPaySchema::getState('install_token', '');
        if (preg_match('/^[a-f0-9]{8}$/', $token)) {
            return $token;
        }

        $token = bin2hex(random_bytes(4));
        NoHoldPaySchema::setState('install_token', $token);

        return $token;
    }

    /**
     * A conflict means this store already created a payment under that reference.
     * Reuse it only when it is still payable AND still priced at what we would
     * quote now, because the reason we are re-quoting may be that the amount
     * changed - in which case handing back the old checkout would send the buyer
     * to exactly the stale price the re-quote existed to replace.
     *
     * The platform search is a substring match across several fields, so results
     * are narrowed to this install's own reference family before any is trusted.
     */
    private static function recoverConflict(array $params, $invoiceId, array $quote, $mode)
    {
        $family = 'whmcs-' . self::installToken() . '-' . (int) $invoiceId;
        $result = NoHoldPayApi::listPaymentsByQuery($params, $family);
        if (!$result['ok'] || !is_array($result['data'])) {
            return null;
        }

        $pattern = '/^' . preg_quote($family, '/') . '(-\d+)?$/';

        foreach ($result['data'] as $payment) {
            if (!is_array($payment)) {
                continue;
            }

            $orderId = NoHoldPayEvents::wireString($payment, 'order_id');
            if ($orderId === '' || !preg_match($pattern, $orderId)) {
                continue;
            }

            $status = NoHoldPayEvents::wireString($payment, 'status');
            if (NoHoldPayStore::isTerminalStatus($status) || $status === 'expired' || $status === 'expired_underpaid') {
                continue;
            }

            if (strcasecmp(NoHoldPayEvents::wireString($payment, 'fiat_currency'), $quote['currency']) !== 0) {
                continue;
            }
            if (NoHoldPayMoney::cmp(NoHoldPayEvents::wireString($payment, 'fiat_amount'), $quote['amount']) !== 0) {
                continue;
            }

            $checkoutUrl = NoHoldPayEvents::wireString($payment, 'checkout_url');
            $paymentId   = NoHoldPayEvents::wireString($payment, 'id');
            if ($checkoutUrl === '' || $paymentId === '') {
                continue;
            }

            // The buyer is only sent here once the ownership row exists. Without
            // it the webhook cannot prove the payment is ours and would refuse to
            // credit it, so a checkout that can never settle is worse than none.
            if (NoHoldPayStore::findByPaymentId($paymentId) === null) {
                NoHoldPayStore::insertPayment(array(
                    'whmcs_invoice_id' => $invoiceId,
                    'payment_id'       => $paymentId,
                    'order_id'         => $orderId,
                    'quoted_amount'    => $quote['amount'],
                    'quoted_currency'  => $quote['currency'],
                    'mode'             => $mode,
                    'checkout_url'     => $checkoutUrl,
                    'status'           => $status,
                    'expires_at'       => self::toDateTime(NoHoldPayEvents::wireString($payment, 'expires_at')),
                    'applied_at'       => null,
                    'applied_amount'   => null,
                    'date_added'       => gmdate('Y-m-d H:i:s'),
                ));
            }

            return $checkoutUrl;
        }

        return null;
    }

    private static function looksLikeUrlRejection(array $result)
    {
        return (int) $result['status'] === 422 && $result['code'] === 'VALIDATION_ERROR';
    }

    /**
     * What the buyer sees. Deliberately neutral: naming a store's configuration
     * fault on a public invoice page leaks operational detail and reads as a
     * broken shop. The exact cause always reaches the activity log.
     */
    private static function buyerErrorFor($code)
    {
        switch ($code) {
            case 'INVOICE_BELOW_CHAIN_MINIMUM':
                return 'Crypto payment is not available for an amount this small. Please choose another payment method.';
            case 'INSUFFICIENT_BALANCE':
                return 'Crypto payment is temporarily unavailable. Please choose another payment method.';
            default:
                return 'We could not start the crypto checkout. Please try again or choose another payment method.';
        }
    }

    private static function toDateTime($value)
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        $timestamp = strtotime($value);

        return ($timestamp === false) ? null : gmdate('Y-m-d H:i:s', $timestamp);
    }

    /**
     * @param bool $always Faults are always recorded. Routine detail is recorded
     *                     only when the merchant has switched debug logging on.
     */
    private static function log(array $params, $message, $always = false)
    {
        if (!$always && empty($params['nhpDebug'])) {
            return;
        }
        if (!function_exists('logActivity')) {
            return;
        }

        logActivity('NoHoldPay: ' . $message);
    }
}
