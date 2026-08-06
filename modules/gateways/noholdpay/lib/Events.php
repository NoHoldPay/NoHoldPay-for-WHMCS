<?php
/**
 * Webhook event routing.
 *
 * Routing is keyed on the envelope's `event` field and NEVER on `data.status`.
 * That is not a style preference: `payment.overpaid` carries
 * `data.status == "confirmed"`, so a status-keyed switch fires the credit path
 * twice for a single overpaid order. The same event is also one of the eight
 * that carry no `fiat_amount`, so a webhook-only amount check would fail open on
 * exactly the event where the amount is guaranteed to differ from the quote.
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

class NoHoldPayEvents
{
    /** Re-verify against the API, then credit the invoice. */
    const ACTION_SETTLE = 'settle';
    /** Record it and move on. No network call, no invoice write. */
    const ACTION_LOG = 'log';
    /** Record it and mark the stored payment row terminal so a fresh quote can be minted. */
    const ACTION_TERMINAL = 'terminal';
    /** A payment we already credited was undone on-chain. Never auto-adjust. */
    const ACTION_REVERSAL = 'reversal';
    /** Recognised, but this module takes no action on it. */
    const ACTION_IGNORE = 'ignore';

    private static $routes = array(
        'payment.awaiting'          => self::ACTION_LOG,
        'payment.detected'          => self::ACTION_LOG,
        'payment.confirming'        => self::ACTION_LOG,
        'payment.confirmed'         => self::ACTION_SETTLE,
        'payment.overpaid'          => self::ACTION_SETTLE,
        'payment.underpaid'         => self::ACTION_LOG,
        'payment.expired_underpaid' => self::ACTION_LOG,
        // Deliberately not terminal. A transaction inside the chain's late-grace
        // window revives an expired payment, so cancelling the invoice here would
        // strand a payment that is still about to confirm.
        'payment.expired'           => self::ACTION_LOG,
        'payment.expired_reorged'   => self::ACTION_REVERSAL,
        'payment.cancelled'         => self::ACTION_TERMINAL,
        'payment.failed'            => self::ACTION_TERMINAL,
        'payment.refund_requested'  => self::ACTION_LOG,
        'payment.refunded'          => self::ACTION_LOG,
    );

    public static function actionFor($event)
    {
        $event = (string) $event;

        return isset(self::$routes[$event]) ? self::$routes[$event] : self::ACTION_IGNORE;
    }

    public static function known()
    {
        return array_keys(self::$routes);
    }

    /**
     * The stored status for an event that closes a payment out.
     *
     * Derived from the ROUTED EVENT, never from the payload's own status field.
     * This file's whole routing rule is that data.status cannot be trusted -
     * payment.overpaid reports itself as "confirmed" - so writing that same field
     * into the row as the terminal marker would reintroduce the problem at the
     * one place it still mattered. A value outside the terminal set leaves the row
     * reusable, and the buyer is handed back a checkout for a dead payment.
     */
    public static function terminalStatusFor($event)
    {
        switch ((string) $event) {
            case 'payment.cancelled':
                return 'cancelled';
            case 'payment.failed':
                return 'failed';
            case 'payment.expired_reorged':
                return 'expired_reorged';
            case 'payment.refunded':
                return 'refunded';
            default:
                return '';
        }
    }

    /**
     * Does this event mean a payment we may already have credited has dropped
     * back below what was invoiced?
     *
     * A reorg has its own path, but a payment can also fall back to underpaid
     * without one. Either way, if the invoice was already settled from it, the
     * money is no longer there and a human has to decide what happens to whatever
     * it paid for.
     */
    public static function unwindsCredit($event)
    {
        return in_array((string) $event, array(
            'payment.underpaid',
            'payment.expired_underpaid',
            'payment.refunded',
        ), true);
    }

    /**
     * Read one scalar off the decoded payload.
     *
     * A JSON null or nested object reaching a string cast raises a conversion
     * notice on modern PHP instead of simply reading as absent, and a notice
     * printed on the callback endpoint corrupts the response body the platform
     * parses. Anything non-scalar is treated as missing.
     */
    public static function wireString(array $payload, $key)
    {
        if (!isset($payload[$key]) || !is_scalar($payload[$key])) {
            return '';
        }

        return trim((string) $payload[$key]);
    }

    /**
     * The admin-visible note body. Plain ASCII, no markup - it is rendered into
     * the WHMCS gateway log and, for the reversal path, into the activity log.
     */
    public static function describe($event, array $data)
    {
        $parts = array('NoHoldPay event: ' . $event);

        $fields = array(
            'payment_id'              => 'Payment',
            'coin_symbol'             => 'Coin',
            'chain_id'                => 'Chain',
            'display_amount_received' => 'Received',
            'display_shortfall'       => 'Shortfall',
            'display_overpaid'        => 'Overpaid',
            'confirmation_type'       => 'Confirmation',
            'refund_tx_hash'          => 'Refund tx',
            'failure_reason'          => 'Reason',
        );

        foreach ($fields as $key => $label) {
            $value = self::wireString($data, $key);
            if ($value !== '') {
                $parts[] = $label . ': ' . $value;
            }
        }

        $tx = self::transactionHash($data);
        if ($tx !== '') {
            $parts[] = 'Tx: ' . $tx;
        }

        return implode(' | ', $parts);
    }

    /**
     * The on-chain reference, from wherever this payload carries it.
     *
     * A webhook payload carries tx_hash at the top level of its data object, but
     * the full payment object returned by the API does not - it carries a list of
     * transactions instead. Both shapes reach the note builder, so both are read.
     */
    public static function transactionHash(array $payload)
    {
        $direct = self::wireString($payload, 'tx_hash');
        if ($direct !== '') {
            return $direct;
        }

        if (isset($payload['transactions']) && is_array($payload['transactions'])) {
            foreach ($payload['transactions'] as $transaction) {
                if (!is_array($transaction)) {
                    continue;
                }
                $hash = self::wireString($transaction, 'tx_hash');
                if ($hash !== '') {
                    return $hash;
                }
            }
        }

        return '';
    }
}
