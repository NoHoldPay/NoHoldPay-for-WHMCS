<?php
/**
 * End-to-end tests for the webhook handler.
 *
 * Run:  php tests/callback_test.php
 *
 * These run the real NoHoldPayCallback against a stub WHMCS, so they prove the
 * handler's control flow: which status each path answers, how many times the
 * invoice is credited, and what survives a storage failure at each point.
 *
 * They prove NOTHING about real WHMCS behaviour. See the header of harness.php.
 */

require_once __DIR__ . '/harness.php';

$GLOBALS['nhp_pass'] = 0;
$GLOBALS['nhp_fail'] = 0;

function group($name)
{
    echo "\n" . $name . "\n";
}

function check($label, $actual, $expected)
{
    if ($actual === $expected) {
        $GLOBALS['nhp_pass']++;
        echo '  ok   ' . $label . "\n";

        return;
    }

    $GLOBALS['nhp_fail']++;
    echo '  FAIL ' . $label . "\n";
    echo '       expected: ' . var_export($expected, true) . "\n";
    echo '       actual:   ' . var_export($actual, true) . "\n";
}

function truthy($label, $actual)
{
    check($label, (bool) $actual, true);
}

/** A confirmed payment the re-verification will agree with. */
function nhp_confirmed_payment(array $overrides = array())
{
    return array_merge(array(
        'status'            => 'confirmed',
        'order_id'          => 'whmcs-a1b2c3d4-42',
        'fiat_amount'       => '49.99000000',
        'fiat_currency'     => 'USD',
        'confirmation_type' => 'full',
    ), $overrides);
}

function nhp_scenario(array $invoiceStatus = array(42 => 'Unpaid'))
{
    NhpSpy::reset();
    NhpSpy::$invoiceStatus = $invoiceStatus;
    NhpSpy::$apiPayment    = nhp_confirmed_payment();
    nhp_seed_payment();
}

// ===========================================================================
group('The happy path');

nhp_scenario();
$answer = nhp_deliver(nhp_envelope('payment.confirmed'));
check('answers 200', $answer['status'], 200);
check('credits the invoice exactly once', count(NhpSpy::$invoicePayments), 1);
check('credits the quoted amount', NhpSpy::$invoicePayments[0]['amount'], '49.99');
check('records no gateway fee', NhpSpy::$invoicePayments[0]['fees'], '0.00');
check('uses a payment-derived transaction id', NhpSpy::$invoicePayments[0]['transid'], 'nhp_pay-1');
truthy('stamps the payment as settled', nhp_payment_row()['applied_at']);
check('records the delivery', count(NhpFakeDb::rows('mod_noholdpay_events')), 1);

// ===========================================================================
group('BLOCKER: a storage failure AFTER the credit must not ask for a retry');

// The platform re-posts the stored payload, so a non-2xx here returns the SAME
// envelope. With the invoice left Unpaid by a partial credit, the status gate
// does not stop the second attempt - so the answer itself is the only guard.
nhp_scenario();
NhpSpy::$failOn = array('recordEvent');
$answer = nhp_deliver(nhp_envelope('payment.confirmed'));

check('answers 200, not 503', $answer['status'], 200);
check('still credited exactly once', count(NhpSpy::$invoicePayments), 1);
truthy('shouts about it in the activity log',
    strpos(NhpSpy::activityText(), 'could not record the webhook delivery') !== false);
truthy('names the invoice that needs checking',
    strpos(NhpSpy::activityText(), 'invoice 42 WAS credited') !== false);

group('BLOCKER: the same, when the settled stamp is what fails');

nhp_scenario();
NhpSpy::$failOn = array('markApplied');
$answer = nhp_deliver(nhp_envelope('payment.confirmed'));
check('answers 200, not 503', $answer['status'], 200);
check('credited exactly once', count(NhpSpy::$invoicePayments), 1);
truthy('shouts that the stamp failed',
    strpos(NhpSpy::activityText(), 'could not mark the payment as settled') !== false);

group('BLOCKER: the same, when BOTH post-credit writes fail');

// The worst case: nothing was stamped and nothing was recorded. A 503 here would
// invite a redelivery that finds applied_at null and the invoice still Unpaid,
// and credit it a second time.
nhp_scenario();
NhpSpy::$failOn = array('markApplied', 'recordEvent');
$answer = nhp_deliver(nhp_envelope('payment.confirmed'));
check('answers 200, not 503', $answer['status'], 200);
check('credited exactly once', count(NhpSpy::$invoicePayments), 1);

group('BLOCKER: the failure that only happens WHEN the database is already down');

// The notification that shouts about a storage failure is itself a database
// write, so the fault that triggers it takes it down too. That one statement was
// left unguarded through three attempts at this file, and it is reachable ONLY
// in this exact combination - which is why 82 passing tests did not see it.
nhp_scenario();
NhpSpy::$failOn = array('markApplied', 'recordEvent', 'logActivity');
$answer = nhp_deliver(nhp_envelope('payment.confirmed'));
check('answers 200, not 503', $answer['status'], 200);
check('credited exactly once', count(NhpSpy::$invoicePayments), 1);

// And the part that actually costs money: prove the redelivery does not credit
// again. This is the full loop the blocker described, end to end.
NhpSpy::$failOn = array();
$answer = nhp_deliver(nhp_envelope('payment.confirmed'));
check('the redelivery still answers 200', $answer['status'], 200);
check('and the invoice is credited ONCE in total, not twice',
    count(NhpSpy::$invoicePayments), 1);

// The realistic production shape of the same hazard. A 200 stops the platform
// redelivering, but it does not stop the SIBLING settle event: a confirmation and
// an overpayment are separate envelopes. With every one of this module's own
// records missing, only WHMCS's own transaction row can stop the second credit.
nhp_scenario();
NhpSpy::$failOn = array('markApplied', 'recordEvent', 'logActivity');
nhp_deliver(nhp_envelope('payment.confirmed', array(), 'evt-1'));
check('the first credit landed', count(NhpSpy::$invoicePayments), 1);

NhpSpy::$failOn = array();
$answer = nhp_deliver(nhp_envelope('payment.overpaid', array(), 'evt-2'));
check('the sibling event answers 200', $answer['status'], 200);
check('and is stopped by WHMCS own transaction record', $answer['body'], 'already credited');
check('so the invoice is credited ONCE in total', count(NhpSpy::$invoicePayments), 1);

group('BLOCKER: a throw from INSIDE addInvoicePayment');

// The helper writes its transaction row and then fires hooks and sends mail, so
// a throw from inside it can leave money moved. Answering 503 there would invite
// a redelivery that credits again, so the ambiguity goes to a human instead.
nhp_scenario();
NhpSpy::$failOn = array('addInvoicePayment');
$answer = nhp_deliver(nhp_envelope('payment.confirmed'));
check('answers 200, not 503', $answer['status'], 200);
check('and says the outcome is uncertain', $answer['body'], 'interrupted after credit');
truthy('and tells the merchant to check the invoice',
    strpos(NhpSpy::activityText(), 'MAY or MAY NOT have been credited') !== false);

// Even with the activity log down as well, the answer must not become a retry.
nhp_scenario();
NhpSpy::$failOn = array('addInvoicePayment', 'logActivity', 'logTransaction');
$answer = nhp_deliver(nhp_envelope('payment.confirmed'));
check('answers 200 even with every log dead', $answer['status'], 200);

// A throw BEFORE any credit is still a genuine retry - the flag must not be
// armed too early, or a real payment would be silently dropped.
nhp_scenario();
NhpSpy::$failOn = array('eventSeen');
$answer = nhp_deliver(nhp_envelope('payment.confirmed'));
check('a pre-credit failure is still retryable', $answer['status'], 503);
check('and nothing was credited', count(NhpSpy::$invoicePayments), 0);

group('BLOCKER: the deterministic variant - an unusable delivery id');

// A delivery id wider than its column used to throw at the record call, which
// sits after the credit. Now it is refused before any work at all.
nhp_scenario();
$answer = nhp_deliver(nhp_envelope('payment.confirmed', array(), str_repeat('x', 200)));
check('refuses an over-long delivery id', $answer['status'], 400);
check('credits nothing', count(NhpSpy::$invoicePayments), 0);
truthy('tells the merchant why', strpos(NhpSpy::activityText(), 'unusably long delivery id') !== false);

nhp_scenario();
$answer = nhp_deliver(nhp_envelope('payment.confirmed', array(), ''));
check('refuses a missing delivery id', $answer['status'], 400);
check('credits nothing', count(NhpSpy::$invoicePayments), 0);
truthy('tells the merchant why', strpos(NhpSpy::activityText(), 'carried no delivery id') !== false);

// ===========================================================================
group('Duplicate and sibling deliveries');

nhp_scenario();
nhp_deliver(nhp_envelope('payment.confirmed'));
$answer = nhp_deliver(nhp_envelope('payment.confirmed'));
check('a redelivery answers 200', $answer['status'], 200);
check('a redelivery is a duplicate', $answer['body'], 'duplicate');
check('and credits nothing further', count(NhpSpy::$invoicePayments), 1);

// payment.overpaid is a DIFFERENT envelope reporting data.status "confirmed", so
// delivery deduplication cannot stop it. The settled stamp does.
nhp_scenario();
nhp_deliver(nhp_envelope('payment.confirmed', array(), 'evt-1'));
$answer = nhp_deliver(nhp_envelope('payment.overpaid', array(), 'evt-2'));
check('a sibling settle event answers 200', $answer['status'], 200);
check('and is refused as already applied', $answer['body'], 'already applied');
check('the invoice is credited exactly once in total', count(NhpSpy::$invoicePayments), 1);

// ===========================================================================
// The pre-lock duplicate check is an OPTIMISATION, not a correctness guard - the
// in-lock check would catch a duplicate anyway. What it saves is a blocking API
// round trip and a lock acquisition on every one of the nine retries a duplicate
// can arrive as, against a rate limit the whole install shares. Pinned here so
// removing it is a visible change rather than a silent regression.
nhp_scenario();
nhp_deliver(nhp_envelope('payment.confirmed'));
$callsAfterFirst = NhpSpy::$apiCalls;
$answer = nhp_deliver(nhp_envelope('payment.confirmed'));
check('a duplicate answers 200', $answer['status'], 200);
check('and costs no further re-verification call', NhpSpy::$apiCalls, $callsAfterFirst);

// The failure notification is wrapped even though the credit-in-flight flag would
// also catch a throw there. The difference is the QUALITY of the diagnosis:
// addInvoicePayment has returned, so the credit is known to have landed and the
// merchant is told exactly that, rather than the flag's vaguer fallback.
nhp_scenario();
NhpSpy::$failOn = array('markApplied', 'recordEvent', 'logActivity');
$answer = nhp_deliver(nhp_envelope('payment.confirmed'));
check('the answer is the normal success body, not the uncertain one', $answer['body'], 'ok');
$logStatuses = array();
foreach (NhpSpy::$transactions as $entry) {
    $logStatuses[] = $entry['status'];
}
check('and the gateway log records a definite success', $logStatuses, array('Success'));

group('Retryable failures record nothing');

nhp_scenario();
NhpSpy::$apiOk = false;
NhpSpy::$apiStatus = 503;
$answer = nhp_deliver(nhp_envelope('payment.confirmed'));
check('an unreachable API answers 503', $answer['status'], 503);
check('records no delivery', count(NhpFakeDb::rows('mod_noholdpay_events')), 0);
check('credits nothing', count(NhpSpy::$invoicePayments), 0);

// The retry must then succeed, which is the whole point of recording nothing.
NhpSpy::$apiOk = true;
NhpSpy::$apiStatus = 200;
$answer = nhp_deliver(nhp_envelope('payment.confirmed'));
check('the redelivery settles', $answer['status'], 200);
check('and credits once', count(NhpSpy::$invoicePayments), 1);

nhp_scenario();
NhpSpy::$lockGranted = false;
$answer = nhp_deliver(nhp_envelope('payment.confirmed'));
check('an unavailable lock answers 503', $answer['status'], 503);
check('and never proceeds unlocked', count(NhpSpy::$invoicePayments), 0);

nhp_scenario();
NhpSpy::$schemaOk = false;
$answer = nhp_deliver(nhp_envelope('payment.confirmed'));
check('an unverifiable schema answers 503', $answer['status'], 503);
check('and credits nothing', count(NhpSpy::$invoicePayments), 0);

nhp_scenario();
NhpSpy::$failOn = array('find');
$answer = nhp_deliver(nhp_envelope('payment.confirmed'));
check('an unreadable store answers 503, not 200', $answer['status'], 503);
check('and credits nothing', count(NhpSpy::$invoicePayments), 0);

// ===========================================================================
group('Refusals that must NOT be retried');

nhp_scenario();
NhpSpy::$apiPayment = nhp_confirmed_payment(array('fiat_amount' => '10.00000000'));
$answer = nhp_deliver(nhp_envelope('payment.confirmed'));
check('less than quoted is refused', $answer['body'], 'not settled');
check('with a terminal 200', $answer['status'], 200);
check('and credits nothing', count(NhpSpy::$invoicePayments), 0);

nhp_scenario(array(42 => 'Paid'));
$answer = nhp_deliver(nhp_envelope('payment.confirmed'));
check('an already-paid invoice is refused', $answer['body'], 'invoice not creditable');
check('and credits nothing', count(NhpSpy::$invoicePayments), 0);

truthy('names the amount and the payment',
    strpos(NhpSpy::activityText(), 'payment of 49.99 USD arrived for invoice 42') !== false
    && strpos(NhpSpy::activityText(), 'Transaction ID: nhp_pay-1') !== false);
// A Paid invoice may be paid by this payment, so the line must not call for a refund.
truthy('and asks to check before refunding',
    strpos(NhpSpy::activityText(), 'before you refund anything') !== false);

nhp_scenario(array(42 => 'Cancelled'));
$answer = nhp_deliver(nhp_envelope('payment.confirmed'));
check('a cancelled invoice answers 200', $answer['status'], 200);
check('is refused', $answer['body'], 'invoice not creditable');
check('and credits nothing', count(NhpSpy::$invoicePayments), 0);
truthy('and says how to record it', strpos(NhpSpy::activityText(), 'bill the order again') !== false);

nhp_scenario(array(42 => 'Collections'));
$answer = nhp_deliver(nhp_envelope('payment.confirmed'));
check('a Collections invoice IS creditable', $answer['status'], 200);
check('and is credited', count(NhpSpy::$invoicePayments), 1);

nhp_scenario();
NhpSpy::$apiPayment = nhp_confirmed_payment(array('confirmation_type' => 'manual'));
$answer = nhp_deliver(nhp_envelope('payment.confirmed'));
check('a manually accepted shortfall is held', $answer['body'], 'held for review');
check('and credits nothing', count(NhpSpy::$invoicePayments), 0);

nhp_scenario();
$answer = nhp_deliver(nhp_envelope('payment.confirmed', array('payment_id' => 'someone-elses')));
check('a foreign payment answers 200', $answer['status'], 200);
check('and is refused', $answer['body'], 'not our payment');
check('and credits nothing', count(NhpSpy::$invoicePayments), 0);

// ===========================================================================
group('A payment accepted long after it expired');

// It carries no transaction hash, because no transaction was recorded for it.
nhp_scenario();
NhpSpy::$apiPayment = nhp_confirmed_payment(array(
    'transactions' => array(),
    'expires_at'   => '2020-01-01T00:00:00Z',
));
$answer = nhp_deliver(nhp_envelope('payment.expired', array('status' => 'expired'), 'evt-1'));
check('the expiry answers 200', $answer['status'], 200);
check('and credits nothing', count(NhpSpy::$invoicePayments), 0);
$answer = nhp_deliver(nhp_envelope('payment.confirmed', array('transaction_count' => 0), 'evt-2'));
check('the late confirmation answers 200', $answer['status'], 200);
check('and credits the invoice once', count(NhpSpy::$invoicePayments), 1);
check('with the quoted amount', NhpSpy::$invoicePayments[0]['amount'], '49.99');
nhp_deliver(nhp_envelope('payment.overpaid', array('status' => 'confirmed'), 'evt-3'));
check('a following overpayment credits nothing more', count(NhpSpy::$invoicePayments), 1);

// ===========================================================================
group('Reversal');

nhp_scenario();
nhp_deliver(nhp_envelope('payment.confirmed', array(), 'evt-1'));
$answer = nhp_deliver(nhp_envelope('payment.expired_reorged', array(), 'evt-2'));
check('a reorg of a credited payment answers 200', $answer['status'], 200);
check('records the reversal once', count(NhpSpy::$reversals), 1);
check('against the original transaction', NhpSpy::$reversals[0]['original'], 'nhp_pay-1');
truthy('escalates to a human', strpos(NhpSpy::activityText(), 'need manual review') !== false);

// paymentReversed is an external side effect, so a later storage failure must not
// invite a redelivery that reverses the same payment again.
nhp_scenario();
nhp_deliver(nhp_envelope('payment.confirmed', array(), 'evt-1'));
NhpSpy::$failOn = array('recordEvent');
$answer = nhp_deliver(nhp_envelope('payment.expired_reorged', array(), 'evt-2'));
check('a storage failure after the reversal still answers 200', $answer['status'], 200);
check('and the reversal ran exactly once', count(NhpSpy::$reversals), 1);

nhp_scenario();
$answer = nhp_deliver(nhp_envelope('payment.expired_reorged', array(), 'evt-2'));
check('a reorg of an uncredited payment answers 200', $answer['status'], 200);
check('and reverses nothing', count(NhpSpy::$reversals), 0);
// The payment is gone, so its row must be stamped terminal - otherwise the
// invoice page would re-offer a checkout for a reorged-out payment.
check('and stamps the row terminal so it is not re-offered', nhp_payment_row()['status'], 'expired_reorged');
truthy('which the module recognises as terminal', NoHoldPayStore::isTerminalStatus(nhp_payment_row()['status']));

// ===========================================================================
group('Terminal status is derived from the event, never from the payload');

// payment.overpaid reports data.status "confirmed". A terminal marker taken from
// that field would be meaningless, and a value outside the terminal set leaves
// the row reusable - handing a buyer a checkout for a dead payment.
nhp_scenario();
$answer = nhp_deliver(nhp_envelope('payment.cancelled', array('status' => 'confirmed')));
check('a cancellation answers 200', $answer['status'], 200);
check('and stores the status the EVENT means', nhp_payment_row()['status'], 'cancelled');
truthy('which the module recognises as terminal',
    NoHoldPayStore::isTerminalStatus(nhp_payment_row()['status']));

nhp_scenario();
nhp_deliver(nhp_envelope('payment.failed', array('status' => 'nonsense')));
check('a failure stores the status the EVENT means', nhp_payment_row()['status'], 'failed');

// A refund ends the payment too, even though it is only logged (not routed as a
// terminal action). The row must still be stamped terminal, or an uncredited
// refunded payment stays reusable and the invoice page re-offers its dead checkout.
nhp_scenario();
$answer = nhp_deliver(nhp_envelope('payment.refunded'));
check('a refund answers 200', $answer['status'], 200);
check('and stamps the row terminal so it is not re-offered', nhp_payment_row()['status'], 'refunded');
truthy('which the module recognises as terminal', NoHoldPayStore::isTerminalStatus(nhp_payment_row()['status']));

// A refund AFTER a credit both stamps the row terminal AND escalates, because the
// invoice was settled from money that no longer exists.
nhp_scenario();
nhp_deliver(nhp_envelope('payment.confirmed', array(), 'evt-1'));
$answer = nhp_deliver(nhp_envelope('payment.refunded', array(), 'evt-2'));
check('a refund after a credit answers 200', $answer['status'], 200);
check('stamps the row refunded', nhp_payment_row()['status'], 'refunded');
truthy('and escalates to a human',
    strpos(NhpSpy::activityText(), 'dropped below the invoiced amount') !== false);

// ===========================================================================
group('Events that only get logged');

foreach (array('payment.awaiting', 'payment.detected', 'payment.confirming', 'payment.underpaid') as $event) {
    nhp_scenario();
    $answer = nhp_deliver(nhp_envelope($event));
    check($event . ' answers 200', $answer['status'], 200);
    check($event . ' credits nothing', count(NhpSpy::$invoicePayments), 0);
    check($event . ' records the delivery', count(NhpFakeDb::rows('mod_noholdpay_events')), 1);
}

// An already-credited payment dropping below the invoiced amount is escalated,
// because WHMCS makes a settled invoice immutable.
nhp_scenario();
nhp_deliver(nhp_envelope('payment.confirmed', array(), 'evt-1'));
$answer = nhp_deliver(nhp_envelope('payment.underpaid', array(), 'evt-2'));
check('an underpayment after a credit answers 200', $answer['status'], 200);
truthy('and escalates to a human',
    strpos(NhpSpy::activityText(), 'dropped below the invoiced amount') !== false);

// ===========================================================================
group('Transport');

nhp_scenario();
$_SERVER['HTTP_X_WEBHOOK_SIGNATURE'] = 't=' . time() . ',v1=' . str_repeat('0', 64);
try {
    $handler = new NhpTestCallback(nhp_gateway_params(), 'noholdpay');
    $handler->handle(nhp_envelope('payment.confirmed'));
    $answer = array('status' => 0);
} catch (NoHoldPayResponded $answered) {
    $answer = array('status' => $answered->status(), 'body' => $answered->body());
}
// Retryable on purpose: a mistyped or half-rotated secret is far commoner than a
// forgery, and losing a real payment costs more than nine pointless retries.
check('a bad signature is retryable', $answer['status'], 500);
check('and credits nothing', count(NhpSpy::$invoicePayments), 0);

nhp_scenario();
$answer = nhp_deliver('not json at all');
check('an unparseable body is refused', $answer['status'], 400);

nhp_scenario();
$answer = nhp_deliver(nhp_envelope('payment.invented_by_the_future'));
check('an unknown event answers 200', $answer['status'], 200);
check('and credits nothing', count(NhpSpy::$invoicePayments), 0);

// ===========================================================================
group('Exhaustive: the invariant must hold under EVERY failure combination');

// Three attempts at this file each guarded the post-credit statements one at a
// time, and each time one was missed - the last one only reachable when two
// other things had already failed. Picking scenarios by hand clearly does not
// find those, so this brute-forces every subset of the injectable failures and
// asserts the two properties that actually matter.
$injectable = array(
    'find', 'eventSeen', 'recordEvent', 'markApplied', 'markStatus',
    'insert', 'logActivity', 'logTransaction', 'addInvoicePayment',
);

$violations   = array();
$combinations = 0;

for ($mask = 0; $mask < (1 << count($injectable)); $mask++) {
    $failures = array();
    foreach ($injectable as $bit => $name) {
        if ($mask & (1 << $bit)) {
            $failures[] = $name;
        }
    }

    $combinations++;

    nhp_scenario();
    NhpSpy::$failOn = $failures;
    $first = nhp_deliver(nhp_envelope('payment.confirmed', array(), 'evt-1'));
    $creditedOnFirst = count(NhpSpy::$invoicePayments);

    // Property 1: if money moved, the answer must not invite a retry.
    if ($creditedOnFirst > 0 && ($first['status'] < 200 || $first['status'] > 299)) {
        $violations[] = 'credited then answered ' . $first['status'] . ' with failures: '
            . (implode(',', $failures) ?: 'none');
        continue;
    }

    // Property 2: even if the platform did redeliver, or a sibling settle event
    // arrives, the invoice must never be credited twice.
    NhpSpy::$failOn = array();
    nhp_deliver(nhp_envelope('payment.overpaid', array(), 'evt-2'));

    if (count(NhpSpy::$invoicePayments) > 1) {
        $violations[] = 'credited ' . count(NhpSpy::$invoicePayments) . ' times with failures: '
            . (implode(',', $failures) ?: 'none');
    }
}

check('every failure combination was exercised', $combinations, 512);
check('no combination credits then asks for a retry, and none credits twice',
    array_slice($violations, 0, 5), array());

// ===========================================================================
echo "\n" . str_repeat('-', 60) . "\n";
echo 'PHP ' . PHP_VERSION . ' | callback end-to-end' . "\n";
echo $GLOBALS['nhp_pass'] . ' passed, ' . $GLOBALS['nhp_fail'] . " failed\n";

exit($GLOBALS['nhp_fail'] === 0 ? 0 : 1);
