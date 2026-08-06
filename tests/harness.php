<?php
/**
 * A stub WHMCS, so the webhook handler can be run end to end without one.
 *
 * WHAT THIS PROVES: the handler's own control flow. Which HTTP status each path
 * answers, how many times addInvoicePayment is called, what is recorded and when,
 * and what happens when a storage operation fails at each point.
 *
 * WHAT THIS DOES NOT PROVE, and must never be mistaken for: anything about real
 * WHMCS behaviour. A stub can only confirm the assumption baked into it. In
 * particular it says nothing about whether the invoice amount handed to a gateway
 * is the total or the balance, whether addInvoicePayment is idempotent, what
 * currency it books in, or how it behaves against a Collections invoice. Those
 * need a real install and are tracked as open questions in the plan.
 */

define('WHMCS', true);
define('NOHOLDPAY_VERSION', 'test');

// ---------------------------------------------------------------------------
// Recorder: what the module did to the outside world.
// ---------------------------------------------------------------------------

class NhpSpy
{
    public static $invoicePayments = array();
    public static $reversals       = array();
    public static $transactions    = array();
    public static $activity        = array();
    public static $moduleCalls     = array();

    /** Operation names that must throw, e.g. 'recordEvent' or 'markApplied'. */
    public static $failOn = array();

    /** Invoice status localAPI will report, keyed by invoice id. */
    public static $invoiceStatus = array();

    /** Payment payload the API re-verification will return. */
    public static $apiPayment = null;
    public static $apiOk      = true;
    public static $apiStatus  = 200;

    /** How many times the handler asked the API to re-verify. */
    public static $apiCalls = 0;

    public static $lockGranted = true;
    public static $schemaOk    = true;

    public static function reset()
    {
        self::$invoicePayments = array();
        self::$reversals       = array();
        self::$transactions    = array();
        self::$activity        = array();
        self::$moduleCalls     = array();
        self::$failOn          = array();
        self::$invoiceStatus   = array();
        self::$apiPayment      = null;
        self::$apiOk           = true;
        self::$apiStatus       = 200;
        self::$apiCalls        = 0;
        self::$lockGranted     = true;
        self::$schemaOk        = true;
        NhpFakeDb::reset();
    }

    public static function shouldFail($operation)
    {
        return in_array($operation, self::$failOn, true);
    }

    /** Every activity line joined, for asserting that something was shouted about. */
    public static function activityText()
    {
        return implode("\n", self::$activity);
    }
}

// ---------------------------------------------------------------------------
// In-memory database behind the fake Capsule.
// ---------------------------------------------------------------------------

class NhpFakeDb
{
    public static $tables = array();

    public static function reset()
    {
        self::$tables = array();
    }

    public static function rows($table)
    {
        return isset(self::$tables[$table]) ? self::$tables[$table] : array();
    }

    public static function put($table, array $row)
    {
        self::$tables[$table][] = $row;
    }
}

require_once __DIR__ . '/fake-capsule.php';

// -------------------------------------------------------------------------
// WHMCS global functions the module calls.
// -------------------------------------------------------------------------

function logTransaction($module, $fields, $status)
{
    if (NhpSpy::shouldFail('logTransaction')) {
        throw new \RuntimeException('simulated database failure on logTransaction');
    }

    NhpSpy::$transactions[] = array('module' => $module, 'fields' => $fields, 'status' => $status);
}

function logActivity($message)
{
    // WHMCS writes this to tblactivitylog, so it fails when the database does -
    // which is precisely when the module reaches for it to shout about a storage
    // failure. Injectable because a suite that cannot fail this call cannot see
    // the worst bug this module has had.
    if (NhpSpy::shouldFail('logActivity')) {
        throw new \RuntimeException('simulated database failure on logActivity');
    }

    NhpSpy::$activity[] = $message;
}

function logModuleCall($module, $action, $request, $response, $processed, $replace = array())
{
    NhpSpy::$moduleCalls[] = array('action' => $action, 'request' => $request, 'replace' => $replace);
}

function addInvoicePayment($invoiceId, $transactionId, $amount, $fees, $gateway)
{
    NhpSpy::$invoicePayments[] = array(
        'invoice_id' => $invoiceId,
        'transid'    => $transactionId,
        'amount'     => $amount,
        'fees'       => $fees,
        'gateway'    => $gateway,
    );

    // WHMCS writes its own transaction row as part of the credit. Modelled here
    // because it is the one record that survives this module's bookkeeping
    // failing, and the duplicate guard reads it.
    NhpFakeDb::put('tblaccounts', array(
        'invoiceid' => $invoiceId,
        'transid'   => $transactionId,
        'amountin'  => $amount,
        'gateway'   => $gateway,
    ));

    // Recorded BEFORE the throw on purpose: the real helper writes its
    // transaction row and only then fires hooks and sends mail, so a failure
    // inside it leaves the money moved.
    if (NhpSpy::shouldFail('addInvoicePayment')) {
        throw new \RuntimeException('simulated failure inside addInvoicePayment');
    }

    return true;
}

function paymentReversed($reversalId, $originalId)
{
    NhpSpy::$reversals[] = array('reversal' => $reversalId, 'original' => $originalId);

    return true;
}

function localAPI($command, array $values = array(), $adminUser = null)
{
    if ($command !== 'GetInvoice') {
        return array('result' => 'error');
    }

    $invoiceId = isset($values['invoiceid']) ? (int) $values['invoiceid'] : 0;
    if (!isset(NhpSpy::$invoiceStatus[$invoiceId])) {
        return array('result' => 'error');
    }

    return array(
        'result'  => 'success',
        'status'  => NhpSpy::$invoiceStatus[$invoiceId],
        'total'   => '49.99',
        'balance' => '49.99',
    );
}

// -------------------------------------------------------------------------
// The module.
// -------------------------------------------------------------------------

$nhpLib = __DIR__ . '/../modules/gateways/noholdpay/lib/';
foreach (array('Money', 'Url', 'Api', 'Webhook', 'Events', 'Verify', 'Credit', 'Schema', 'Store', 'Invoice', 'Callback') as $nhpClass) {
    require_once $nhpLib . $nhpClass . '.php';
}

/**
 * The handler under test, with its one outbound request redirected at the seam
 * the class provides. Nothing else about the handler is replaced.
 */
class NhpTestCallback extends NoHoldPayCallback
{
    protected function fetchPayment($paymentId)
    {
        NhpSpy::$apiCalls++;

        return array(
            'ok'      => NhpSpy::$apiOk,
            'status'  => NhpSpy::$apiStatus,
            'data'    => NhpSpy::$apiPayment,
            'meta'    => null,
            'code'    => NhpSpy::$apiOk ? '' : 'API_ERROR',
            'message' => '',
        );
    }
}

// -------------------------------------------------------------------------
// Scenario helpers.
// -------------------------------------------------------------------------

function nhp_seed_payment(array $overrides = array())
{
    NoHoldPaySchema::ensure();

    NhpFakeDb::put('mod_noholdpay_payments', array_merge(array(
        'whmcs_invoice_id' => 42,
        'payment_id'       => 'pay-1',
        'order_id'         => 'whmcs-a1b2c3d4-42',
        'quoted_amount'    => '49.99',
        'quoted_currency'  => 'USD',
        'mode'             => 'live',
        'checkout_url'     => 'https://pay.example.com/pay-1',
        'status'           => 'awaiting_payment',
        'expires_at'       => null,
        'applied_at'       => null,
        'applied_amount'   => null,
        'date_added'       => gmdate('Y-m-d H:i:s'),
    ), $overrides));
}

function nhp_payment_row()
{
    $rows = NhpFakeDb::rows('mod_noholdpay_payments');

    return $rows ? reset($rows) : null;
}

function nhp_gateway_params()
{
    return array(
        'type'                => 'Invoices',
        'nhpApiKey'           => 'pk_live_' . str_repeat('a', 32),
        'nhpWebhookSecret'    => 'shh-secret',
        'nhpWebhookTolerance' => '300',
    );
}

function nhp_envelope($event, array $data = array(), $deliveryId = 'evt-1')
{
    return json_encode(array(
        'id'         => $deliveryId,
        'event'      => $event,
        'created_at' => gmdate('c'),
        'data'       => array_merge(array('payment_id' => 'pay-1', 'status' => 'confirmed'), $data),
    ));
}

/**
 * Deliver one webhook and return the answer.
 *
 * @return array{status:int, body:string}
 */
function nhp_deliver($body, array $paramOverrides = array())
{
    $params = array_merge(nhp_gateway_params(), $paramOverrides);

    $signature = 't=' . time() . ',v1=' . hash_hmac('sha256', time() . '.' . $body, $params['nhpWebhookSecret']);
    $_SERVER['HTTP_X_WEBHOOK_SIGNATURE'] = $signature;

    try {
        $handler = new NhpTestCallback($params, 'noholdpay');
        $handler->handle($body);
    } catch (NoHoldPayResponded $answered) {
        return array('status' => $answered->status(), 'body' => $answered->body());
    } catch (\Throwable $escaped) {
        return array('status' => 0, 'body' => 'ESCAPED: ' . get_class($escaped) . ': ' . $escaped->getMessage());
    }

    return array('status' => 0, 'body' => 'HANDLER RETURNED WITHOUT ANSWERING');
}
