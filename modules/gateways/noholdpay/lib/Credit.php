<?php
/**
 * How much to credit an invoice, given a verified payment.
 *
 * This is a state machine, not a single number, because the platform routinely
 * produces four different settlement shapes and crediting the same figure for all
 * of them is wrong in two opposite directions:
 *
 *   - Credit the full quote for a merchant-accepted shortfall and WHMCS marks the
 *     invoice Paid for money the merchant never received, then fires provisioning
 *     on it. Silent merchant loss.
 *   - Credit only what arrived on a tolerance confirmation and the invoice never
 *     reaches a zero balance, so it never closes, never provisions, and every
 *     rounding-level shortfall becomes a manual write-off ticket.
 *
 * The empty-string "full balance due" sentinel is never used. It resolves at CALL
 * time, so a late-fee debit note landing between the quote and the webhook would
 * close the invoice for more than the customer paid. WHMCS's own two documents
 * also disagree on whether that sentinel means the balance or the total, so its
 * behaviour on a credit-applied invoice is not knowable from the documentation.
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

class NoHoldPayCredit
{
    /** Exact, or a shortfall inside the merchant's configured tolerance. */
    const FULL = 'full';
    /** More arrived than was quoted. Credit the quote only. */
    const OVERPAID = 'overpaid';
    /** A merchant accepted an arbitrary shortfall. Needs a human. */
    const MANUAL_REVIEW = 'manual_review';

    /**
     * Confirmation kinds that may close an invoice.
     *
     * An ALLOWLIST, not a blocklist. A blocklist that only rejected the one known
     * bad value would credit the full quote for any future confirmation kind the
     * platform introduces, sight unseen, and the first anyone would know is an
     * invoice closed for money nobody received.
     *
     * The empty string is included because the field is nullable on the payment
     * object, and an absent value on a payment that already passed verification
     * carries no evidence of a shortfall. Any other value is held for a human.
     */
    private static $closesInvoice = array('full', 'tolerance', '');

    /**
     * @param array  $payment Payment object from GET /api/v1/payments/{id}.
     * @param array  $row     Stored mod_noholdpay_payments row.
     * @param string $event   The webhook event that triggered settlement.
     *
     * @return array{credit: bool, amount: ?string, outcome: string, note: string}
     */
    public static function resolve(array $payment, array $row, $event = '')
    {
        $quoted = isset($row['quoted_amount']) ? (string) $row['quoted_amount'] : '';

        // Without a quote there is no defensible figure to credit. This should be
        // unreachable - a row cannot be written without one - but the alternative
        // to refusing is passing an empty amount, which WHMCS reads as the "full
        // balance due" sentinel and would close the invoice for whatever it
        // happens to owe right now.
        if (!NoHoldPayMoney::isAmount($quoted)) {
            return array(
                'credit'  => false,
                'amount'  => null,
                'outcome' => self::MANUAL_REVIEW,
                'note'    => 'NoHoldPay: this payment has no recorded quote, so there is no amount '
                    . 'that can safely be credited. The invoice was NOT marked paid and needs '
                    . 'manual review.',
            );
        }

        $confirmationType = NoHoldPayEvents::wireString($payment, 'confirmation_type');

        // A merchant may accept ANY shortfall from the NoHoldPay dashboard, so a
        // manual confirmation carries no bound at all - it could be 1% or 90%.
        //
        // The shortfall is deliberately not computed here. The API exposes what
        // arrived only in crypto smallest units and as a percentage, never as a
        // fiat figure, so deriving one would mean FX arithmetic on the money path,
        // on an install where bcmath may not even be present, and then writing the
        // result into WHMCS as though it were authoritative.
        //
        // Recording nothing is the honest failure direction: the funds are already
        // in the merchant's own wallet, the invoice stays Unpaid so no automation
        // fires, and the merchant who chose to accept the shortfall records the
        // amount they actually received.
        if (!in_array($confirmationType, self::$closesInvoice, true)) {
            return array(
                'credit'  => false,
                'amount'  => null,
                'outcome' => self::MANUAL_REVIEW,
                'note'    => 'NoHoldPay: this payment settled for less than the invoiced amount, or in '
                    . 'a way this module does not recognise (' . ($confirmationType === '' ? 'unknown' : $confirmationType)
                    . '). The invoice was NOT marked paid. Record a payment for the amount you actually '
                    . 'received, then mark the invoice paid. ' . self::received($payment),
            );
        }

        // Overpayment is identified by the event, not by comparing amounts. The
        // payment object reports the amount that was INVOICED, not the amount that
        // arrived, so an amount comparison here can never detect a surplus.
        if ($event === 'payment.overpaid') {
            return array(
                'credit'  => true,
                'amount'  => $quoted,
                'outcome' => self::OVERPAID,
                'note'    => 'NoHoldPay: more was received than the invoice required. Only the '
                    . 'invoiced amount was credited. The surplus is in your own wallet and was not '
                    . 'turned into account credit. ' . self::received($payment),
            );
        }

        $note = 'NoHoldPay payment confirmed. ' . self::received($payment);
        if ($confirmationType === 'tolerance') {
            $note .= ' This payment settled within the underpayment tolerance configured in your '
                . 'NoHoldPay dashboard, so a small shortfall was absorbed.';
        }

        return array(
            'credit'  => true,
            'amount'  => $quoted,
            'outcome' => self::FULL,
            'note'    => $note,
        );
    }

    private static function received(array $payment)
    {
        $bits = array();

        foreach (array('display_amount_received' => 'Received', 'display_shortfall' => 'Shortfall') as $key => $label) {
            $value = NoHoldPayEvents::wireString($payment, $key);
            if ($value !== '') {
                $bits[] = $label . ': ' . $value;
            }
        }

        $coin  = NoHoldPayEvents::wireString($payment, 'selected_coin_symbol');
        $chain = NoHoldPayEvents::wireString($payment, 'selected_chain_id');
        if ($coin !== '' && $chain !== '') {
            $bits[] = $coin . ' on ' . $chain;
        }

        $tx = NoHoldPayEvents::transactionHash($payment);
        if ($tx !== '') {
            $bits[] = 'Tx: ' . $tx;
        }

        return $bits ? implode('. ', $bits) . '.' : '';
    }

    /**
     * The transaction id recorded against the invoice.
     *
     * Keyed on the PAYMENT id, never a webhook envelope id. Envelope ids are
     * per-delivery, so a transaction id derived from one would be different for
     * every event and would defeat any duplicate detection that keys on it. The
     * payment id is stable for the whole lifecycle.
     */
    public static function transactionId($paymentId)
    {
        return 'nhp_' . (string) $paymentId;
    }
}
