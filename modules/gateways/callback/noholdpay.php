<?php
/**
 * NoHoldPay webhook endpoint.
 *
 * Bootstrap and transport only. Every decision that can move money lives in
 * NoHoldPayCallback, which is exercised end to end by the test suite because it
 * answers by throwing rather than by calling exit().
 *
 * Output is buffered from the first statement. WHMCS ships with display_errors
 * commonly enabled, and a single notice from anything loaded below would send the
 * headers - after which http_response_code() is a silent no-op and every
 * deliberate 503 in the handler degrades to 200. On this endpoint 200 means
 * "delivered", so that would permanently discard a confirmed payment. The buffer
 * is discarded before the real answer is written.
 */

ob_start();

// Read the signed bytes before anything else can touch the input stream, and
// exactly once. Verifying a re-encoded copy of the JSON would compare a different
// string and fail every time. Read through a bounded stream so an oversized body
// is never fully buffered into memory - one byte past the cap is enough to detect
// it.
$noholdpayInput   = fopen('php://input', 'rb');
$noholdpayRawBody = '';
if ($noholdpayInput !== false) {
    $noholdpayRawBody = (string) stream_get_contents($noholdpayInput, 262144 + 1);
    fclose($noholdpayInput);
}

require_once __DIR__ . '/../../../init.php';
require_once __DIR__ . '/../../../includes/gatewayfunctions.php';
require_once __DIR__ . '/../../../includes/invoicefunctions.php';

$noholdpayLib = __DIR__ . '/../noholdpay/lib/';
foreach (array(
    'Money', 'Url', 'Api', 'Webhook', 'Events', 'Verify',
    'Credit', 'Schema', 'Store', 'Invoice', 'Callback',
) as $noholdpayClass) {
    require_once $noholdpayLib . $noholdpayClass . '.php';
}

if (!defined('NOHOLDPAY_VERSION')) {
    define('NOHOLDPAY_VERSION', '1.0.1');
}

/**
 * The read bound above must stay one byte past the handler's cap, or an oversized
 * body would be truncated into something that looks valid and fails only its
 * signature check. Asserted here so the two cannot drift apart silently.
 */
if (NoHoldPayWebhook::MAX_BODY_BYTES !== 262144) {
    noholdpay_emit(500, 'body size limits are inconsistent');
}

$gatewayModuleName = 'noholdpay';
$gatewayParams     = getGatewayVariables($gatewayModuleName);

if (empty($gatewayParams['type'])) {
    noholdpay_emit(503, 'module not active');
}

try {
    $noholdpayHandler = new NoHoldPayCallback($gatewayParams, $gatewayModuleName);
    $noholdpayHandler->handle($noholdpayRawBody);

    // handle() always answers by throwing, so arriving here is a bug in it.
    noholdpay_emit(500, 'handler returned without answering');
} catch (NoHoldPayResponded $answered) {
    noholdpay_emit($answered->status(), $answered->body());
} catch (\Throwable $unexpected) {
    if (function_exists('logTransaction')) {
        logTransaction($gatewayModuleName, array(
            'note' => 'the webhook handler failed unexpectedly: ' . $unexpected->getMessage(),
        ), 'Retry');
    }
    noholdpay_emit(503, 'handler error');
}

/**
 * Discard anything the bootstrap printed, then answer. Discarding is deliberate:
 * on this endpoint the only legitimate output is ours, and a stray notice reaching
 * the wire would corrupt the body the platform parses.
 */
function noholdpay_emit($status, $body)
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    if (!headers_sent()) {
        http_response_code((int) $status);
        header('Content-Type: text/plain; charset=utf-8');
    }

    echo $body;
    exit;
}
