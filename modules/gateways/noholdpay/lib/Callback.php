<?php
/**
 * The webhook handler.
 *
 * Kept out of the endpoint file so it can be exercised end to end by the test
 * suite. The endpoint does bootstrap and transport; everything that decides
 * whether money moves lives here, and answers by throwing NoHoldPayResponded
 * rather than by calling exit().
 *
 * Three invariants govern this file. Each exists because breaking it loses or
 * duplicates real money.
 *
 * 1. NOTHING IS RECORDED AS HANDLED UNTIL THE WORK IT REPRESENTS HAS FINISHED.
 *    The platform re-posts the stored payload on every retry, so the envelope id
 *    is byte-identical across all attempts. Marking a delivery seen up front
 *    means any later failure that asks for a redelivery gets one, and that
 *    redelivery is then dismissed as a duplicate.
 *
 * 2. ONCE MONEY HAS MOVED, NO PATH MAY ANSWER NON-2XX. addInvoicePayment is not
 *    idempotent, so a retry after a successful credit credits again. The invoice
 *    status gate stops that for a FULL credit (the invoice is Paid by then) but
 *    NOT for a partial one, which is an expected shape here - a late fee added
 *    after the buyer was quoted leaves the invoice Unpaid after a correct credit.
 *    Everything after the credit is therefore best-effort with loud failure.
 *
 * 3. A DATABASE FAILURE IS NEVER AN ANSWER. Store lookups throw rather than
 *    returning a value, so "this payment is not ours" and "the database is
 *    unreachable" cannot collapse into the same 200.
 *
 * checkCbTransID and checkCbInvoiceID are deliberately unused. checkCbTransID's
 * scope is every gateway and every invoice on the install, so one on-chain
 * transaction paying two invoices makes it reject the second - and it signals
 * that by calling die(), which emits 200. checkCbInvoiceID counts an invoice in
 * any status as valid.
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/** Carries the answer out of the handler. The endpoint turns it into a response. */
class NoHoldPayResponded extends \RuntimeException
{
    private $status;
    private $body;

    public function __construct($status, $body)
    {
        parent::__construct((string) $body);
        $this->status = (int) $status;
        $this->body   = (string) $body;
    }

    public function status()
    {
        return $this->status;
    }

    public function body()
    {
        return $this->body;
    }
}

class NoHoldPayCallback
{
    /** Wider than any real envelope id, and the width of the column that stores it. */
    const MAX_DELIVERY_ID_BYTES = 191;

    private $params;
    private $module;

    /**
     * Set the instant before addInvoicePayment is called, and never cleared.
     *
     * Once this is true a credit may have been applied, and the answer to this
     * delivery can no longer be a retry - whatever goes wrong afterwards. Three
     * separate attempts at this file guarded the statements after the credit one
     * at a time, and each time one was missed. Guarding the STATE instead of the
     * statements means a future line added below the credit cannot recreate the
     * bug: the outermost handler reads this flag, not a list of what was wrapped.
     *
     * It is set BEFORE the call rather than after because addInvoicePayment fires
     * hooks and sends mail after writing its transaction row, so a throw from
     * inside it can also leave money moved.
     */
    private $creditInFlight = false;

    public function __construct(array $gatewayParams, $module)
    {
        $this->params = $gatewayParams;
        $this->module = (string) $module;
    }

    /** @throws NoHoldPayResponded always. */
    public function handle($rawBody)
    {
        $rawBody = is_string($rawBody) ? $rawBody : '';

        $this->verifyTransport($rawBody);

        $body       = json_decode($rawBody, true);
        if (!is_array($body)) {
            $this->log(array('error' => 'body is not valid JSON'), 'Rejected');
            $this->respond(400, 'invalid body');
        }

        $event      = NoHoldPayEvents::wireString($body, 'event');
        $deliveryId = NoHoldPayEvents::wireString($body, 'id');
        $data       = (isset($body['data']) && is_array($body['data'])) ? $body['data'] : array();
        $paymentId  = NoHoldPayEvents::wireString($data, 'payment_id');

        $this->requireUsableDeliveryId($deliveryId, $event);

        $action = NoHoldPayEvents::actionFor($event);
        if ($action === NoHoldPayEvents::ACTION_IGNORE) {
            $this->log(array('event' => $event, 'note' => 'no action for this event'), 'Ignored');
            $this->respond(200, 'ignored');
        }

        $context = $this->loadContext($event, $deliveryId, $paymentId);

        if ($action === NoHoldPayEvents::ACTION_SETTLE) {
            $this->settleFlow($event, $deliveryId, $data, $context);
        }

        if ($action === NoHoldPayEvents::ACTION_REVERSAL) {
            $this->reversalFlow($event, $deliveryId, $data, $context);
        }

        $this->recordOnly($event, $deliveryId, $data, $context);
    }

    // -----------------------------------------------------------------------
    // Transport
    // -----------------------------------------------------------------------

    private function verifyTransport($rawBody)
    {
        if (strlen($rawBody) > NoHoldPayWebhook::MAX_BODY_BYTES) {
            $this->log(array('error' => 'payload too large', 'bytes' => strlen($rawBody)), 'Rejected');
            $this->respond(400, 'payload too large');
        }

        $signature = $this->signatureHeader();

        $reason = NoHoldPayWebhook::failureReason(
            $rawBody,
            $signature,
            isset($this->params['nhpWebhookSecret']) ? $this->params['nhpWebhookSecret'] : '',
            isset($this->params['nhpWebhookTolerance']) ? $this->params['nhpWebhookTolerance'] : null
        );

        if ($reason === '') {
            return;
        }

        // Only facts available before the body is decoded. The delivery id lives
        // inside the body, and decoding it here to make the log prettier would
        // undo the point of verifying first.
        $this->log(array(
            'reason'           => $reason,
            'signature_header' => ($signature === '') ? 'missing' : 'present',
            'body_bytes'       => strlen($rawBody),
        ), 'Verification failed');

        // The reason leads the body so it is readable in the delivery view of the
        // NoHoldPay dashboard without anyone needing to find a log file.
        $this->respond(NoHoldPayWebhook::statusForReason($reason), $reason . ' (signature not accepted)');
    }

    private function signatureHeader()
    {
        if (isset($_SERVER['HTTP_X_WEBHOOK_SIGNATURE']) && is_scalar($_SERVER['HTTP_X_WEBHOOK_SIGNATURE'])) {
            return (string) $_SERVER['HTTP_X_WEBHOOK_SIGNATURE'];
        }

        if (function_exists('getallheaders')) {
            foreach ((array) getallheaders() as $name => $value) {
                if (strcasecmp($name, 'X-Webhook-Signature') === 0 && is_scalar($value)) {
                    return (string) $value;
                }
            }
        }

        return '';
    }

    /**
     * A delivery that cannot be deduplicated must be refused BEFORE any work.
     *
     * Both failures below are pure input validation, and validating them here
     * rather than at the point of use is the whole point: the record call sits
     * after the credit, so a deterministic throw there would answer non-2xx with
     * the money already moved, and every retry would repeat it.
     *
     * The refusal is permanent because retrying cannot change the id. It is also
     * shouted, because a genuine payment being refused is something a merchant
     * has to know about rather than discover in a log.
     */
    private function requireUsableDeliveryId($deliveryId, $event)
    {
        if ($deliveryId !== '' && strlen($deliveryId) <= self::MAX_DELIVERY_ID_BYTES) {
            return;
        }

        $problem = ($deliveryId === '') ? 'carried no delivery id' : 'carried an unusably long delivery id';

        $this->log(array(
            'event' => $event,
            'note'  => 'the delivery ' . $problem . ', so it cannot be deduplicated and was refused',
        ), 'Rejected');

        $this->notify('a webhook ' . $problem . ' and was refused, because it could not be safely '
            . 'deduplicated. If a payment is missing against an invoice, this is why. Event: ' . $event);

        $this->respond(400, 'unusable delivery id');
    }

    // -----------------------------------------------------------------------
    // Shared context
    // -----------------------------------------------------------------------

    /**
     * Resolve ownership and the already-handled check, or answer.
     *
     * The stored row is the only proof this payment was created by this store for
     * this invoice. Without it two installs sharing one API key would settle each
     * other's invoices. The lookup is by payment id and spans every row for the
     * invoice, including quotes later superseded, because a buyer may still have
     * an older checkout open in another tab.
     */
    private function loadContext($event, $deliveryId, $paymentId)
    {
        try {
            $row = NoHoldPayStore::findByPaymentId($paymentId);

            if ($row === null) {
                $this->log(array(
                    'event'      => $event,
                    'payment_id' => $paymentId,
                    'note'       => 'no payment with this id was created by this store',
                ), 'Ignored');
                $this->respond(200, 'not our payment');
            }

            // A read, not a claim. Nothing is written until an outcome is reached.
            if (NoHoldPayStore::eventSeen($deliveryId)) {
                $this->respond(200, 'duplicate');
            }
        } catch (NoHoldPayStoreException $e) {
            $this->log(array(
                'event'      => $event,
                'payment_id' => $paymentId,
                'note'       => 'storage was unavailable: ' . $e->getMessage(),
            ), 'Retry');
            $this->respond(503, 'storage unavailable');
        }

        return array(
            'row'        => $row,
            'invoice_id' => (int) $row['whmcs_invoice_id'],
            'payment_id' => (string) $row['payment_id'],
        );
    }

    // -----------------------------------------------------------------------
    // Events that only need recording
    // -----------------------------------------------------------------------

    private function recordOnly($event, $deliveryId, array $data, array $context)
    {
        $invoiceId = $context['invoice_id'];
        $status    = 'Recorded';
        $extra     = array();

        try {
            // Stamp the stored row terminal for any event that closes the payment
            // out, whichever action routed it here. cancelled and failed arrive as
            // terminal events, but a refund also ends the payment while only being
            // logged, and an unstamped row is still seen as reusable by the invoice
            // page, which would hand a buyer back a checkout for a payment that no
            // longer exists. The value is derived from the ROUTED EVENT, never from
            // data.status: this module already decided not to trust that field,
            // because payment.overpaid reports itself as "confirmed". The row is
            // stamped, never deleted, so a later event stays attributable.
            $terminalStatus = NoHoldPayEvents::terminalStatusFor($event);
            if ($terminalStatus !== '') {
                NoHoldPayStore::markStatus($context['payment_id'], $terminalStatus);
                $status = 'Closed';
            }

            if (!empty($context['row']['applied_at']) && NoHoldPayEvents::unwindsCredit($event)) {
                // A payment we already credited has dropped below what was
                // invoiced. WHMCS makes a settled invoice immutable, so nothing is
                // adjusted here. This is escalated exactly like a reorg.
                $note = 'A crypto payment that was already credited to invoice ' . $invoiceId
                    . ' has dropped below the invoiced amount (' . $event . '). The invoice still shows as '
                    . 'settled and needs manual review.';
                $this->notify($note);
                $extra  = array('note' => $note);
                $status = 'Manual review';
            }

            $this->log(array_merge(array(
                'event'      => $event,
                'invoice_id' => $invoiceId,
                'detail'     => NoHoldPayEvents::describe($event, $data),
            ), $extra), $status);

            NoHoldPayStore::recordEvent($deliveryId, $event, $invoiceId);
        } catch (NoHoldPayStoreException $e) {
            // Nothing irreversible happened on this path, so a redelivery is
            // genuinely useful. markStatus is idempotent and a repeated note is
            // harmless.
            $this->log(array(
                'event'      => $event,
                'invoice_id' => $invoiceId,
                'note'       => 'storage was unavailable: ' . $e->getMessage(),
            ), 'Retry');
            $this->respond(503, 'storage unavailable');
        }

        $this->respond(200, 'recorded');
    }

    // -----------------------------------------------------------------------
    // Reversal
    // -----------------------------------------------------------------------

    /**
     * A payment that was already credited was undone on-chain.
     *
     * This is the only path on which the platform can un-confirm money. WHMCS
     * makes a non-draft invoice immutable, so there is no way to edit the credit
     * away and nothing is adjusted automatically. paymentReversed is an EXTERNAL
     * side effect, so it runs under the per-invoice lock and, once it has run,
     * this path answers 200 whatever happens next - a redelivery would reverse
     * the same payment again and tell the admin a second, contradictory story.
     */
    private function reversalFlow($event, $deliveryId, array $data, array $context)
    {
        $invoiceId = $context['invoice_id'];
        $paymentId = $context['payment_id'];

        if (empty($context['row']['applied_at'])) {
            // Nothing was credited, so there is nothing to reverse. The payment is
            // gone, though, so stamp the row terminal before recording - left
            // reusable, the invoice page could hand a buyer back a checkout for a
            // reorged-out payment. This throws on a storage failure, which becomes
            // a retryable answer, and the stamp is idempotent on redelivery.
            NoHoldPayStore::markStatus($paymentId, NoHoldPayEvents::terminalStatusFor($event));
            $this->recordAndAnswer($deliveryId, $event, $invoiceId, array(
                'event'      => $event,
                'invoice_id' => $invoiceId,
                'detail'     => NoHoldPayEvents::describe($event, $data),
                'note'       => 'nothing had been credited for this payment, so nothing was reversed',
            ), 'Recorded', 'recorded');
        }

        $this->withLock($invoiceId, function () use ($event, $deliveryId, $data, $invoiceId, $paymentId) {
            if (NoHoldPayStore::eventSeen($deliveryId)) {
                $this->respond(200, 'duplicate');
            }

            $original = NoHoldPayCredit::transactionId($paymentId);
            $message  = 'A crypto payment that was already credited to invoice ' . $invoiceId
                . ' was reversed on-chain and no longer exists. The invoice and any service it paid '
                . 'for need manual review. Original transaction: ' . $original;

            $reversed = false;
            if (function_exists('paymentReversed')) {
                try {
                    paymentReversed($original . '-reversal', $original);
                    $reversed = true;
                } catch (\Throwable $e) {
                    $reversed = false;
                }
            }

            // Past this point the reversal has been attempted against WHMCS and
            // cannot be taken back, so the answer is fixed at 200.
            $this->recordAndAnswerAfterSideEffect($deliveryId, $event, $invoiceId, array(
                'event'             => $event,
                'invoice_id'        => $invoiceId,
                'payment_id'        => $paymentId,
                'detail'            => NoHoldPayEvents::describe($event, $data),
                'reversal_recorded' => $reversed ? 'yes' : 'no',
                'note'              => $message,
            ), 'Reversed', 'reversal recorded', $message . ($reversed
                ? ' A reversal was recorded.'
                : ' A reversal could NOT be recorded automatically.'));
        });
    }

    // -----------------------------------------------------------------------
    // Settlement
    // -----------------------------------------------------------------------

    private function settleFlow($event, $deliveryId, array $data, array $context)
    {
        $invoiceId = $context['invoice_id'];
        $paymentId = $context['payment_id'];

        // Cheap, local and network-free, so it goes before the round trip. On an
        // install whose tables cannot be verified every retry would otherwise burn
        // a blocking API call for a decision that needed no network at all.
        if (!NoHoldPaySchema::assertCurrent()) {
            $this->log(array(
                'invoice_id' => $invoiceId,
                'note'       => 'module tables are not in the expected shape, refusing to settle',
            ), 'Retry');
            $this->respond(503, 'storage not ready');
        }

        $verifyResult = $this->fetchPayment($paymentId);
        $verdict      = NoHoldPayVerify::verdict($verifyResult, $context['row'], NoHoldPayApi::mode($this->params));

        if (NoHoldPayVerify::isRetryable($verdict)) {
            $this->log(array(
                'event'      => $event,
                'invoice_id' => $invoiceId,
                'payment_id' => $paymentId,
                'note'       => 'could not re-verify yet, asking for redelivery',
            ), 'Retry');
            $this->respond(503, 'verification pending');
        }

        $this->withLock($invoiceId, function () use ($event, $deliveryId, $verifyResult, $verdict, $context) {
            $this->settleUnderLock($event, $deliveryId, $verifyResult, $verdict, $context);
        });
    }

    private function settleUnderLock($event, $deliveryId, array $verifyResult, $verdict, array $context)
    {
        $invoiceId = $context['invoice_id'];
        $paymentId = $context['payment_id'];

        // Re-read inside the lock. A concurrent delivery may have settled this
        // payment between the ownership check and the lock being granted.
        if (NoHoldPayStore::eventSeen($deliveryId)) {
            $this->respond(200, 'duplicate');
        }

        $current = NoHoldPayStore::findByPaymentId($paymentId);
        if ($current === null) {
            $this->log(array(
                'invoice_id' => $invoiceId,
                'payment_id' => $paymentId,
                'note'       => 'the stored payment row could not be re-read inside the lock',
            ), 'Retry');
            $this->respond(503, 'storage unavailable');
        }

        // A single payment produces more than one settle-class event: a
        // confirmation and, when more arrived than was invoiced, an overpayment.
        // They are separate envelopes with separate ids, so delivery
        // deduplication does not stop the second one. This does.
        if (!empty($current['applied_at'])) {
            $this->recordAndAnswer($deliveryId, $event, $invoiceId, array(
                'event'      => $event,
                'invoice_id' => $invoiceId,
                'payment_id' => $paymentId,
                'note'       => 'already credited, no further payment applied',
            ), 'Duplicate', 'already applied');
        }

        if ($verdict !== NoHoldPayVerify::OK) {
            $explanation = NoHoldPayVerify::explain($verdict, $context['row']);
            $this->recordAndAnswer($deliveryId, $event, $invoiceId, array(
                'event'      => $event,
                'invoice_id' => $invoiceId,
                'payment_id' => $paymentId,
                'verdict'    => $verdict,
                'note'       => $explanation,
            ), 'Manual review', 'not settled', 'invoice ' . $invoiceId . '. ' . $explanation);
        }

        // Read directly rather than through checkCbInvoiceID, which counts an
        // invoice in any status as valid. An unreadable status is unknown, never
        // payable.
        $status = NoHoldPayInvoice::status($invoiceId);
        if ($status === null) {
            $this->log(array(
                'invoice_id' => $invoiceId,
                'note'       => 'could not read the invoice status, asking for redelivery',
            ), 'Retry');
            $this->respond(503, 'invoice unreadable');
        }

        if (!NoHoldPayInvoice::isCreditable($status)) {
            // A payment can be accepted long after it expired, so this line may be
            // all the merchant ever reads about it. It names the payment, and it
            // never says that money is owed back: a Paid invoice may have been paid
            // by this very payment, when our own bookkeeping failed after the credit.
            $quoted = isset($current['quoted_amount']) ? (string) $current['quoted_amount'] : '';
            $amount = NoHoldPayMoney::isAmount($quoted)
                ? ' of ' . trim($quoted . ' ' . (isset($current['quoted_currency']) ? $current['quoted_currency'] : ''))
                : '';
            $next = ($status === 'Cancelled')
                ? 'Record it on the client account under this transaction ID, or bill the order again.'
                : 'Check the transactions on this invoice before you refund anything. It may already be '
                    . 'paid by this payment or in another way.';
            $note = 'A confirmed crypto payment' . $amount . ' arrived for invoice ' . $invoiceId
                . ', which is currently ' . $status . ' and cannot accept a payment. '
                . 'The funds are in your own wallet. This needs manual review. ' . $next
                . ' Transaction ID: ' . NoHoldPayCredit::transactionId($paymentId);
            $this->recordAndAnswer($deliveryId, $event, $invoiceId, array(
                'invoice_id'     => $invoiceId,
                'payment_id'     => $paymentId,
                'invoice_status' => $status,
                'note'           => $note,
            ), 'Manual review', 'invoice not creditable', $note);
        }

        // The guard that survives our own bookkeeping failing. applied_at above
        // is stamped by this module, so if that write ever fails the flag is
        // absent and a later sibling event would credit again. WHMCS's own
        // transaction row is written by the credit itself and outlives that.
        if (NoHoldPayStore::creditAlreadyRecorded(NoHoldPayCredit::transactionId($paymentId))) {
            $this->recordAndAnswer($deliveryId, $event, $invoiceId, array(
                'event'      => $event,
                'invoice_id' => $invoiceId,
                'payment_id' => $paymentId,
                'note'       => 'WHMCS already holds a transaction for this payment, so nothing further '
                    . 'was credited. This module had not recorded it, which points at an earlier '
                    . 'storage failure worth checking.',
            ), 'Duplicate', 'already credited');
        }

        $payment  = isset($verifyResult['data']) && is_array($verifyResult['data']) ? $verifyResult['data'] : array();
        $decision = NoHoldPayCredit::resolve($payment, $context['row'], $event);

        if (!$decision['credit']) {
            $this->recordAndAnswer($deliveryId, $event, $invoiceId, array(
                'invoice_id' => $invoiceId,
                'payment_id' => $paymentId,
                'outcome'    => $decision['outcome'],
                'note'       => $decision['note'],
            ), 'Manual review', 'held for review', 'invoice ' . $invoiceId . '. ' . $decision['note']);
        }

        $this->applyCredit($event, $deliveryId, $context, $decision);
    }

    /**
     * The credit itself, and everything after it.
     *
     * addInvoicePayment is called outside any transaction of ours: it is
     * ionCube-encoded, fires hooks and sends mail, and may commit on its own, so
     * an inner commit would silently end a transaction we thought we held.
     *
     * The amount is always explicit. WHMCS reads an empty amount as the full
     * balance due, resolved at call time, so a late fee added after the buyer was
     * quoted would close the invoice for more than they paid. The fee argument is
     * always zero: the platform fee comes from prepaid credit and is not netted
     * out of the settlement, so recording it would understate revenue in every
     * WHMCS report.
     */
    private function applyCredit($event, $deliveryId, array $context, array $decision)
    {
        $invoiceId = $context['invoice_id'];
        $paymentId = $context['payment_id'];

        // Armed BEFORE the call, not after: addInvoicePayment writes its
        // transaction row and then fires hooks and sends mail, so a throw from
        // inside it can also leave money moved.
        $this->creditInFlight = true;

        addInvoicePayment(
            $invoiceId,
            NoHoldPayCredit::transactionId($paymentId),
            $decision['amount'],
            '0.00',
            $this->module
        );

        // ------------------------------------------------------------------
        // POINT OF NO RETURN. The money has moved and cannot be un-moved.
        //
        // Nothing below may answer non-2xx. A redelivery would call
        // addInvoicePayment again, and for a PARTIAL credit the invoice is still
        // Unpaid, so the status gate would not stop it. Every failure here is
        // therefore recorded loudly and swallowed.
        // ------------------------------------------------------------------
        $failures = array();

        // Ordered by consequence. The stamp is the guard that stops the sibling
        // settle-class event, so it is attempted first and twice.
        if (!$this->tryTwice(function () use ($paymentId, $decision) {
            NoHoldPayStore::markApplied($paymentId, $decision['amount']);
        })) {
            $failures[] = 'could not mark the payment as settled';
        }

        if (!$this->tryTwice(function () use ($deliveryId, $event, $invoiceId) {
            NoHoldPayStore::recordEvent($deliveryId, $event, $invoiceId);
        })) {
            $failures[] = 'could not record the webhook delivery';
        }

        $this->quietly(function () use ($invoiceId, $paymentId, $decision, $context, $failures) {
            $this->log(array(
                'invoice_id'     => $invoiceId,
                'payment_id'     => $paymentId,
                'amount'         => $decision['amount'],
                'currency'       => (string) $context['row']['quoted_currency'],
                'outcome'        => $decision['outcome'],
                'marked_settled' => $failures ? 'NO' : 'yes',
                'note'           => $decision['note'],
            ), 'Success');
        });

        $this->quietly(function () {
            NoHoldPayStore::pruneEventsOccasionally();
        });

        if ($failures) {
            // Wrapped, even though the credit-in-flight flag would also catch a
            // throw here. This message is the ACCURATE one: addInvoicePayment has
            // returned, so the credit is known to have landed, and the merchant
            // is told exactly that. Letting it throw instead falls back to the
            // flag's vaguer "may or may not have been credited". Both are safe;
            // only this one is precise.
            $this->quietly(function () use ($invoiceId, $paymentId, $decision, $context, $failures) {
                $this->notify(
                    'invoice ' . $invoiceId . ' WAS credited ' . $decision['amount'] . ' '
                    . (string) $context['row']['quoted_currency'] . ', but this module '
                    . implode(' and ', $failures) . '. If another crypto event arrives for the '
                    . 'same payment it may be credited a second time. Check the transactions on '
                    . 'this invoice. Payment: ' . $paymentId
                );
            });
        }

        $this->respond(200, 'ok');
    }

    // -----------------------------------------------------------------------
    // Plumbing
    // -----------------------------------------------------------------------

    /**
     * Run under the per-invoice advisory lock, releasing it on every exit.
     *
     * A lock that cannot be taken is answered 503 rather than proceeding
     * unlocked. Racing two credits is not an acceptable degraded mode, and on a
     * pooled or managed MySQL the failure is transient anyway.
     */
    private function withLock($invoiceId, callable $work)
    {
        if (!NoHoldPayStore::acquireLock($invoiceId)) {
            $this->log(array(
                'invoice_id' => $invoiceId,
                'note'       => 'could not take the per-invoice lock, asking for redelivery',
            ), 'Retry');
            $this->respond(503, 'busy');
        }

        try {
            $work();
        } catch (NoHoldPayResponded $answered) {
            NoHoldPayStore::releaseLock($invoiceId);
            throw $answered;
        } catch (\Throwable $e) {
            // Throwable, not Exception: a TypeError raised inside an
            // ionCube-encoded WHMCS helper is an Error, and letting it escape
            // would skip the release and leave no log entry.
            NoHoldPayStore::releaseLock($invoiceId);

            // The single decision that keeps this file honest. If a credit may
            // already have been applied, a retry could apply it again - and the
            // invoice status gate only stops that when the credit was FULL, not
            // when it was partial. So the ambiguity is handed to a human rather
            // than resolved by guessing, and the delivery is closed out.
            //
            // A payment that was never actually credited leaves the invoice
            // visibly unpaid, which is recoverable. A payment credited twice
            // provisions services and mints account credit a customer can spend,
            // which is not.
            if ($this->creditInFlight) {
                $this->quietly(function () use ($invoiceId, $e) {
                    $this->notify('invoice ' . $invoiceId . ' was interrupted while a crypto payment '
                        . 'was being applied (' . $e->getMessage() . '). It MAY or MAY NOT have been '
                        . 'credited, and this module will not try again in case it was. Check the '
                        . 'transactions on this invoice.');
                });
                $this->quietly(function () use ($invoiceId, $e) {
                    $this->log(array(
                        'invoice_id' => $invoiceId,
                        'note'       => 'interrupted while applying the payment: ' . $e->getMessage(),
                    ), 'Manual review');
                });
                $this->respond(200, 'interrupted after credit');
            }

            $this->log(array(
                'invoice_id' => $invoiceId,
                'note'       => 'interrupted before completing: ' . $e->getMessage(),
            ), 'Retry');
            $this->respond(503, 'interrupted');
        }

        NoHoldPayStore::releaseLock($invoiceId);
    }

    /**
     * Record the delivery, then answer.
     *
     * For outcomes where nothing irreversible has happened yet, so a storage
     * failure may legitimately propagate and become a redelivery request.
     */
    private function recordAndAnswer($deliveryId, $event, $invoiceId, array $fields, $logStatus, $body, $notify = null)
    {
        if ($notify !== null) {
            $this->notify($notify);
        }
        $this->log($fields, $logStatus);
        NoHoldPayStore::recordEvent($deliveryId, $event, $invoiceId);
        $this->respond(200, $body);
    }

    /**
     * The same, but for an outcome reached AFTER something that cannot be undone.
     *
     * Everything here is best-effort with loud failure. A non-2xx would invite a
     * redelivery, and a redelivery would repeat the side effect - reversing the
     * same payment twice, or crediting the same invoice twice.
     */
    private function recordAndAnswerAfterSideEffect($deliveryId, $event, $invoiceId, array $fields, $logStatus, $body, $notify = null)
    {
        if ($notify !== null) {
            $this->quietly(function () use ($notify) {
                $this->notify($notify);
            });
        }

        $this->quietly(function () use ($fields, $logStatus) {
            $this->log($fields, $logStatus);
        });

        $recorded = $this->tryTwice(function () use ($deliveryId, $event, $invoiceId) {
            NoHoldPayStore::recordEvent($deliveryId, $event, $invoiceId);
        });

        if (!$recorded) {
            $this->quietly(function () use ($invoiceId, $event) {
                $this->notify('invoice ' . $invoiceId . ': the ' . $event . ' delivery was acted on but '
                    . 'could not be recorded, so a redelivery would act on it again. Check this invoice.');
            });
        }

        $this->respond(200, $body);
    }

    /**
     * Both swallowers below re-throw NoHoldPayResponded on principle.
     *
     * It extends RuntimeException, so a catch(\Throwable) here would eat an
     * answer whole and leave the handler running past the point it meant to
     * stop. No closure passed to either of these responds today, but that is a
     * property of today's callers rather than of these helpers, and it is exactly
     * the kind of thing a later edit breaks silently.
     */
    private function tryTwice(callable $work)
    {
        for ($attempt = 0; $attempt < 2; $attempt++) {
            try {
                $work();

                return true;
            } catch (NoHoldPayResponded $answered) {
                throw $answered;
            } catch (\Throwable $e) {
                // Retried once, then reported. Never rethrown: the caller is past
                // the point where a failure may be answered with a retry.
            }
        }

        return false;
    }

    private function quietly(callable $work)
    {
        try {
            $work();
        } catch (NoHoldPayResponded $answered) {
            throw $answered;
        } catch (\Throwable $e) {
            // Diagnostics must never be the reason a credited payment is retried.
        }
    }

    /**
     * The only outbound request this handler makes.
     *
     * Isolated so the four-verdict ladder and everything downstream of it can be
     * exercised without a network. The verdict logic is the last line between an
     * authentic-looking webhook and a credited invoice, so it has to be testable.
     */
    protected function fetchPayment($paymentId)
    {
        return NoHoldPayApi::getPayment($this->params, $paymentId);
    }

    /**
     * @throws NoHoldPayResponded
     */
    private function respond($status, $body)
    {
        throw new NoHoldPayResponded($status, $body);
    }

    /**
     * Gateway-log entry. Never receives the gateway params: that array holds the
     * decrypted API key and the decrypted webhook secret, and the log is readable
     * by any admin with billing access and survives in database backups.
     */
    private function log(array $fields, $status)
    {
        if (function_exists('logTransaction')) {
            logTransaction($this->module, $fields, $status);
        }
    }

    private function notify($message)
    {
        if (function_exists('logActivity')) {
            logActivity('NoHoldPay: ' . $message);
        }
    }
}
