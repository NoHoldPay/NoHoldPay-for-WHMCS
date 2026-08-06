<?php
/**
 * Independent re-verification of a settle-class webhook before any invoice write.
 *
 * This is the ONLY check standing between an HMAC-authentic webhook and marking
 * an invoice paid, so every non-ok verdict fails CLOSED. A "if the re-check fails,
 * trust the webhook" fallback would destroy the entire value of the step.
 *
 * The comparison is against the figure we QUOTED, carried with the currency we
 * quoted it in - never against the invoice's live balance. The balance is mutable:
 * a late-fee debit note can raise it after the buyer was already quoted, and
 * comparing against it would classify a buyer who paid exactly what we asked as a
 * mismatch and record nothing at all for funds already in the merchant's wallet.
 *
 * Pure by construction. The API result is passed in rather than fetched here, so
 * every branch is table-testable with no network and no stub.
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

class NoHoldPayVerify
{
    /** Retryable. Answer non-2xx and record NOTHING so the platform redelivers. */
    const TRANSIENT = 'transient';
    /** Our configuration is wrong. Never credit, but stop retrying. */
    const CONFIG = 'config';
    /** The key's mode no longer matches the mode the payment was created under. */
    const MODE_MISMATCH = 'mode_mismatch';
    /** The payment does not match what we quoted. Never credit. */
    const MISMATCH = 'mismatch';
    /** Safe to settle. */
    const OK = 'ok';

    /** Platform states that mean "not resolved yet", not "wrong". */
    private static $inFlight = array('pending', 'awaiting_payment', 'payment_detected', 'confirming');

    /**
     * @param array $apiResult Envelope from NoHoldPayApi::request().
     * @param array $row       Stored mod_noholdpay_payments row.
     * @param string $keyMode  Mode of the currently configured API key.
     */
    public static function verdict(array $apiResult, array $row, $keyMode)
    {
        if (empty($apiResult['ok'])) {
            return self::classifyFailure($apiResult, $row, $keyMode);
        }

        $payment = isset($apiResult['data']) && is_array($apiResult['data']) ? $apiResult['data'] : array();
        if (!$payment) {
            return self::TRANSIENT;
        }

        $status = NoHoldPayEvents::wireString($payment, 'status');
        if ($status !== 'confirmed') {
            return in_array($status, self::$inFlight, true) ? self::TRANSIENT : self::MISMATCH;
        }

        // The stored order_id is compared byte-for-byte. An integer cast would be
        // catastrophic here: our order references look like "whmcs-42", and
        // (int) "whmcs-42" is 0, so every comparison against a cast invoice id
        // would collapse to 0 === 0 and pass.
        $storedOrderId = isset($row['order_id']) ? (string) $row['order_id'] : '';
        $apiOrderId    = NoHoldPayEvents::wireString($payment, 'order_id');
        if ($storedOrderId === '' || !hash_equals($storedOrderId, $apiOrderId)) {
            return self::MISMATCH;
        }

        $quotedCurrency = isset($row['quoted_currency']) ? (string) $row['quoted_currency'] : '';
        $apiCurrency    = NoHoldPayEvents::wireString($payment, 'fiat_currency');
        if ($quotedCurrency === '' || strcasecmp($quotedCurrency, $apiCurrency) !== 0) {
            return self::MISMATCH;
        }

        $quotedAmount = isset($row['quoted_amount']) ? (string) $row['quoted_amount'] : '';
        $apiAmount    = NoHoldPayEvents::wireString($payment, 'fiat_amount');

        $comparison = NoHoldPayMoney::cmp($apiAmount, $quotedAmount);
        if ($comparison === null || $comparison < 0) {
            return self::MISMATCH;
        }

        return self::OK;
    }

    private static function classifyFailure(array $apiResult, array $row, $keyMode)
    {
        $code   = isset($apiResult['code']) ? (string) $apiResult['code'] : '';
        $status = isset($apiResult['status']) ? (int) $apiResult['status'] : 0;

        if ($code === 'NO_API_KEY') {
            return self::CONFIG;
        }

        // A transport failure, a rate limit, or an upstream error are all
        // recoverable by redelivery. Anything else 4xx is our problem, not theirs.
        if ($status === 0 || $status === 429 || $status >= 500) {
            return self::TRANSIENT;
        }

        // Swapping a test key for a live one while test-mode payments are still
        // open makes every one of them 404. Reported as its own verdict so the
        // admin note can name the cause instead of a generic configuration error.
        if ($status === 404) {
            $rowMode = isset($row['mode']) ? (string) $row['mode'] : '';
            if ($rowMode !== '' && $keyMode !== '' && $rowMode !== $keyMode) {
                return self::MODE_MISMATCH;
            }
        }

        return self::CONFIG;
    }

    /** Only a transient verdict may be retried. Everything else is answered 200. */
    public static function isRetryable($verdict)
    {
        return $verdict === self::TRANSIENT;
    }

    public static function explain($verdict, array $row)
    {
        switch ($verdict) {
            case self::MODE_MISMATCH:
                $rowMode = isset($row['mode']) ? (string) $row['mode'] : 'unknown';
                return 'This payment was created with a ' . $rowMode
                    . ' mode API key, but the gateway is now configured with a key for a different mode. '
                    . 'The invoice was NOT marked paid. Restore the original key to settle it.';
            case self::CONFIG:
                return 'NoHoldPay reported this payment confirmed, but it could not be re-verified. '
                    . 'Check the API key on the gateway configuration screen. The invoice was NOT marked paid.';
            case self::MISMATCH:
                return 'NoHoldPay reported this payment confirmed, but the amount, currency or order '
                    . 'reference did not match what this store quoted. The invoice was NOT marked paid '
                    . 'and needs manual review.';
            default:
                return '';
        }
    }
}
