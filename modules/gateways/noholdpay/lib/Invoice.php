<?php
/**
 * Reading a WHMCS invoice back, safely.
 *
 * Constraints this works around, all verified against WHMCS's own documentation:
 *
 * - localAPI's third argument (an admin username) is optional from WHMCS 7.2
 *   onward, so this works from the client-session context of a gateway module and
 *   from a callback with no authenticated user at all. No admin credential is
 *   configured or stored anywhere.
 * - GetInvoice exposes `balance` ("The amount left to pay on the invoice") but NO
 *   currency field, and `tblinvoices` has neither a currency nor a balance column
 *   (both are computed at read time). WHMCS\Billing\Invoice, which older modules
 *   use to read the currency, was withdrawn from the 9.0 class documentation.
 *   So the currency is snapshotted at quote time instead of read back here.
 * - Reads are advisory. A failed read is "unknown", never "not paid", and callers
 *   fail closed on it.
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

class NoHoldPayInvoice
{
    /**
     * Statuses an incoming payment may be credited against.
     *
     * Collections is included deliberately. It is an overdue but still owed
     * invoice, which is the population most likely to be paid late in crypto, and
     * it is also where WHMCS leaves an invoice after a payment reversal. Refusing
     * it would decline credit for funds already in the merchant's wallet.
     */
    private static $creditable = array('Unpaid', 'Payment Pending', 'Collections');

    public static function get($invoiceId)
    {
        if (!function_exists('localAPI')) {
            return null;
        }

        try {
            $result = localAPI('GetInvoice', array('invoiceid' => (int) $invoiceId));
        } catch (\Throwable $e) {
            return null;
        }

        if (!is_array($result) || !isset($result['result']) || $result['result'] !== 'success') {
            return null;
        }

        return $result;
    }

    /** @return string|null Null means "could not read", never "not payable". */
    public static function status($invoiceId)
    {
        $invoice = self::get($invoiceId);
        if ($invoice === null || !isset($invoice['status'])) {
            return null;
        }

        return (string) $invoice['status'];
    }

    public static function isCreditable($status)
    {
        return in_array((string) $status, self::$creditable, true);
    }

    public static function isSettled($status)
    {
        return in_array((string) $status, array('Paid', 'Refunded'), true);
    }

    /**
     * The amount still owed, as a decimal string, or null when it cannot be read.
     *
     * Used only as a cross-check against the figure WHMCS handed the gateway, and
     * only when the two are known to be in the same currency. See the amount
     * authority in the gateway module for why they are not always comparable.
     */
    public static function balance($invoiceId)
    {
        $invoice = self::get($invoiceId);
        if ($invoice === null || !isset($invoice['balance'])) {
            return null;
        }

        return NoHoldPayMoney::toAmountString($invoice['balance']);
    }
}
