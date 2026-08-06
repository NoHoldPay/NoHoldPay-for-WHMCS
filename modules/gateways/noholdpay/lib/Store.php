<?php
/**
 * Reads and writes for this module's own tables.
 *
 * WHMCS has no per-invoice metadata store, so the payment table is doing two jobs:
 * it memoises the quote so the invoice page does not mint a payment per render,
 * and it is the OWNERSHIP oracle. Without the second job, two WHMCS stores sharing
 * one API key would fulfil each other's invoices.
 *
 * Rows are never deleted, only stamped terminal. A superseded payment is still a
 * payment a buyer may have open in another tab, and if its webhook arrives after
 * the row is gone the merchant holds the crypto while the invoice shows unpaid.
 *
 * EVERY method here throws on a database failure rather than returning a value.
 * That is deliberate and it is a money-path property: "not found" and "could not
 * look up" must never collapse into one answer. A swallowed exception that
 * returned null would let a transient database blip look exactly like "this
 * payment is not ours", which the caller answers 200 - permanently discarding a
 * confirmed payment.
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

use WHMCS\Database\Capsule;

/** A database operation failed. The caller must ask for redelivery, never assume. */
class NoHoldPayStoreException extends \RuntimeException
{
}

class NoHoldPayStore
{
    /** Terminal platform states. A payment in one of these can never revive. */
    private static $terminal = array('cancelled', 'failed', 'expired_reorged', 'refunded');

    /**
     * A buyer who repeatedly applies and removes account credit re-quotes each
     * time. Every mint holds capacity against the merchant's in-flight limit, and
     * on some chains consumes a per-payment reference from a small pool, so the
     * loop is bounded and fails with a message rather than silently.
     *
     * Counted as ATTEMPTS, not as stored rows: a create that fails stores nothing,
     * so counting rows would leave the marker path unbounded against a crawler.
     */
    const MAX_MINTS_PER_INVOICE = 12;

    /** @throws NoHoldPayStoreException */
    public static function latestForInvoice($invoiceId)
    {
        try {
            $row = Capsule::table(NoHoldPaySchema::PAYMENTS)
                ->where('whmcs_invoice_id', (int) $invoiceId)
                ->orderBy('date_added', 'desc')
                ->first();

            return $row ? (array) $row : null;
        } catch (\Throwable $e) {
            throw new NoHoldPayStoreException('could not read the payment history for this invoice');
        }
    }

    /**
     * The ownership check. Spans every row for the invoice, current or superseded.
     *
     * @return array|null Null means the payment is genuinely unknown to this store.
     * @throws NoHoldPayStoreException when the lookup itself could not be performed.
     */
    public static function findByPaymentId($paymentId)
    {
        $paymentId = (string) $paymentId;
        if ($paymentId === '') {
            return null;
        }

        try {
            $row = Capsule::table(NoHoldPaySchema::PAYMENTS)->where('payment_id', $paymentId)->first();

            return $row ? (array) $row : null;
        } catch (\Throwable $e) {
            throw new NoHoldPayStoreException('could not look up the payment');
        }
    }

    /** @throws NoHoldPayStoreException */
    public static function insertPayment(array $row)
    {
        // MySQL strict mode is explicitly unsupported by WHMCS, so an over-length
        // value is TRUNCATED rather than rejected. Two payment ids sharing a long
        // prefix would then collapse to one key and a real event would be
        // discarded as a duplicate, with no error anywhere. Every bounded column
        // is checked, not just the obvious ones.
        $limits = array(
            'payment_id'      => 191,
            'order_id'        => 191,
            'quoted_amount'   => 64,
            'quoted_currency' => 8,
            'mode'            => 8,
            'status'          => 32,
            'applied_amount'  => 64,
        );
        foreach ($limits as $field => $limit) {
            if (isset($row[$field]) && strlen((string) $row[$field]) > $limit) {
                throw new NoHoldPayStoreException('a stored value exceeded its column width: ' . $field);
            }
        }

        try {
            Capsule::table(NoHoldPaySchema::PAYMENTS)->insert($row);
        } catch (\Throwable $e) {
            throw new NoHoldPayStoreException('could not record the payment');
        }

        return true;
    }

    /** @throws NoHoldPayStoreException */
    public static function markApplied($paymentId, $amount)
    {
        try {
            Capsule::table(NoHoldPaySchema::PAYMENTS)
                ->where('payment_id', (string) $paymentId)
                ->update(array(
                    'applied_at'     => gmdate('Y-m-d H:i:s'),
                    'applied_amount' => (string) $amount,
                ));
        } catch (\Throwable $e) {
            throw new NoHoldPayStoreException('could not stamp the payment as credited');
        }

        return true;
    }

    /** @throws NoHoldPayStoreException */
    public static function markStatus($paymentId, $status)
    {
        try {
            Capsule::table(NoHoldPaySchema::PAYMENTS)
                ->where('payment_id', (string) $paymentId)
                ->update(array('status' => NoHoldPayApi::capBytes((string) $status, 32)));
        } catch (\Throwable $e) {
            throw new NoHoldPayStoreException('could not update the payment status');
        }

        return true;
    }

    public static function isTerminalStatus($status)
    {
        return in_array((string) $status, self::$terminal, true);
    }

    /**
     * Has WHMCS itself already recorded this credit?
     *
     * The last line of defence, and the only one that does not depend on this
     * module's own tables. If a credit lands but every subsequent bookkeeping
     * write fails, applied_at is never stamped and the delivery is never
     * recorded - so a later sibling event (a confirmation followed by an
     * overpayment, which are separate envelopes) would find no trace and credit
     * the invoice a second time. WHMCS's own transaction row survives that,
     * because it was written by the credit itself.
     *
     * Scoped to this gateway AND this transaction id. That is deliberately
     * narrower than WHMCS's own checkCbTransID helper, whose scope is every
     * gateway and every invoice on the install - so one on-chain transaction
     * paying two invoices makes it reject the second, and it reports that by
     * calling die(), which emits HTTP 200 and silently discards the payment.
     *
     * @throws NoHoldPayStoreException so an unreadable answer is never read as "no".
     */
    public static function creditAlreadyRecorded($transactionId)
    {
        $transactionId = (string) $transactionId;
        if ($transactionId === '') {
            return false;
        }

        try {
            return Capsule::table('tblaccounts')
                ->where('gateway', 'noholdpay')
                ->where('transid', $transactionId)
                ->exists();
        } catch (\Throwable $e) {
            throw new NoHoldPayStoreException('could not check whether this payment was already credited');
        }
    }

    // -----------------------------------------------------------------------
    // Delivery deduplication
    //
    // The platform re-posts the STORED payload on every retry, so the envelope id
    // is byte-identical across all attempts and is the correct dedup key. It is
    // NOT the payment id: every event for one payment carries a different
    // envelope id.
    //
    // Reading and writing are separate operations on purpose. The write must not
    // happen until the work it represents has actually completed, or a retryable
    // failure after the write would be dismissed as a duplicate and the delivery
    // lost for good.
    // -----------------------------------------------------------------------

    /** @throws NoHoldPayStoreException */
    public static function eventSeen($eventId)
    {
        $eventId = (string) $eventId;
        if ($eventId === '') {
            return false;
        }

        try {
            return Capsule::table(NoHoldPaySchema::EVENTS)->where('event_id', $eventId)->exists();
        } catch (\Throwable $e) {
            throw new NoHoldPayStoreException('could not check whether this delivery was already handled');
        }
    }

    /**
     * Record a delivery as handled. Call this only once the outcome is final.
     *
     * @throws NoHoldPayStoreException
     */
    public static function recordEvent($eventId, $event, $invoiceId)
    {
        $eventId = (string) $eventId;
        if ($eventId === '') {
            return false;
        }
        if (strlen($eventId) > 191) {
            throw new NoHoldPayStoreException('the delivery id is longer than the column that stores it');
        }

        try {
            $affected = Capsule::connection()->affectingStatement(
                'INSERT IGNORE INTO ' . NoHoldPaySchema::EVENTS
                . ' (event_id, event, invoice_id, date_added) VALUES (?, ?, ?, ?)',
                array($eventId, NoHoldPayApi::capBytes((string) $event, 64), (int) $invoiceId, gmdate('Y-m-d H:i:s'))
            );

            return $affected > 0;
        } catch (\Throwable $e) {
            throw new NoHoldPayStoreException('could not record the delivery');
        }
    }

    // -----------------------------------------------------------------------
    // Mint attempts
    // -----------------------------------------------------------------------

    public static function mintAttempts($invoiceId)
    {
        return (int) NoHoldPaySchema::getState('mints:' . (int) $invoiceId, '0');
    }

    public static function recordMintAttempt($invoiceId)
    {
        $next = self::mintAttempts($invoiceId) + 1;
        NoHoldPaySchema::setState('mints:' . (int) $invoiceId, (string) $next);

        return $next;
    }

    // -----------------------------------------------------------------------
    // Locking
    // -----------------------------------------------------------------------

    /**
     * @return bool True only on a confirmed acquisition. A NULL result means the
     *              lock could not be evaluated at all, which is treated as failure -
     *              the caller answers a retryable status rather than proceeding
     *              unlocked. Racing two credits is not an acceptable degraded mode.
     */
    public static function acquireLock($invoiceId, $timeoutSeconds = 10)
    {
        try {
            $rows   = Capsule::select(
                'SELECT GET_LOCK(?, ?) AS got',
                array(NoHoldPaySchema::lockName($invoiceId), (int) $timeoutSeconds)
            );
            $result = isset($rows[0]) ? (array) $rows[0] : array();

            return isset($result['got']) && (string) $result['got'] === '1';
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function releaseLock($invoiceId)
    {
        try {
            Capsule::select('SELECT RELEASE_LOCK(?) AS released', array(NoHoldPaySchema::lockName($invoiceId)));
        } catch (\Throwable $e) {
            // Nothing useful to do. MySQL releases a session's locks when the
            // connection ends, so this cannot leak beyond the request.
        }
    }

    /**
     * Drop deduplication rows well outside both the retry window and the longest
     * late-grace revival window, so pruning can never re-arm a duplicate credit,
     * and drop per-invoice mint counters for invoices with no recent checkout.
     *
     * Called opportunistically and at most once a day. A gateway module cannot
     * register a cron hook, so there is no scheduled entry point to hang this on.
     */
    public static function pruneEventsOccasionally()
    {
        $last = (int) NoHoldPaySchema::getState('events_pruned_at', '0');
        if ($last > (time() - 86400)) {
            return 0;
        }

        NoHoldPaySchema::setState('events_pruned_at', (string) time());

        try {
            $cutoff = gmdate('Y-m-d H:i:s', time() - (NoHoldPaySchema::EVENT_RETENTION_DAYS * 86400));

            $removed = (int) Capsule::table(NoHoldPaySchema::EVENTS)->where('date_added', '<', $cutoff)->delete();

            // Drop mint counters whose invoice has had no checkout inside the
            // retention window. The counter only bounds re-quoting while a checkout
            // is live, so a long-inactive invoice's counter is dead weight, and it
            // is the one part of the state table that grows without bound with the
            // number of invoices. Table names are constants, both values are bound.
            // The subquery reads a DIFFERENT table (payments), so referencing the
            // state row it deletes is allowed. Best-effort: a failure here is
            // swallowed like the events prune and retried the next day.
            Capsule::connection()->affectingStatement(
                'DELETE FROM ' . NoHoldPaySchema::STATE
                . ' WHERE k LIKE ? AND NOT EXISTS ('
                . ' SELECT 1 FROM ' . NoHoldPaySchema::PAYMENTS . ' p'
                . ' WHERE p.whmcs_invoice_id = CAST(SUBSTRING(' . NoHoldPaySchema::STATE . '.k, 7) AS UNSIGNED)'
                . ' AND p.date_added >= ?)',
                array('mints:%', $cutoff)
            );

            return $removed;
        } catch (\Throwable $e) {
            return 0;
        }
    }
}
