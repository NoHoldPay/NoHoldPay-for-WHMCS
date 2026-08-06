<?php
/**
 * Dependency-free test runner.
 *
 * No PHPUnit and no composer, matching the module's own zero-dependency rule.
 * Run it directly:
 *
 *   php tests/run.php
 *
 * Every case below is either an invariant the money path depends on or a
 * regression from a real incident on a sibling integration. Nothing here needs
 * WHMCS, a database or a network, so the whole suite runs on any PHP that can
 * load the module.
 *
 * Run it on every PHP version the module claims to support, and run it twice on
 * each: once with bcmath loaded and once without. The pure-string comparison
 * fallback is a live money-path branch, because bcmath is only a recommended
 * WHMCS extension and not a required one.
 */

define('WHMCS', true);
define('NOHOLDPAY_VERSION', 'test');

$lib = __DIR__ . '/../modules/gateways/noholdpay/lib/';
require_once $lib . 'Money.php';
require_once $lib . 'Url.php';
require_once $lib . 'Api.php';
require_once $lib . 'Webhook.php';
require_once $lib . 'Events.php';
require_once $lib . 'Verify.php';
require_once $lib . 'Credit.php';

$GLOBALS['nhp_pass'] = 0;
$GLOBALS['nhp_fail'] = 0;
$GLOBALS['nhp_group'] = '';

function group($name)
{
    $GLOBALS['nhp_group'] = $name;
    echo "\n" . $name . "\n";
}

function check($label, $actual, $expected)
{
    $ok = ($actual === $expected);
    if ($ok) {
        $GLOBALS['nhp_pass']++;
        echo "  ok   " . $label . "\n";
    } else {
        $GLOBALS['nhp_fail']++;
        echo "  FAIL " . $label . "\n";
        echo "       expected: " . var_export($expected, true) . "\n";
        echo "       actual:   " . var_export($actual, true) . "\n";
    }
}

function truthy($label, $actual)
{
    check($label, (bool) $actual, true);
}

function falsy($label, $actual)
{
    check($label, (bool) $actual, false);
}

/** Exercise a private static without widening the production surface. */
function callPrivate($class, $method, array $args = array())
{
    $ref = new ReflectionMethod($class, $method);
    $ref->setAccessible(true);

    return $ref->invokeArgs(null, $args);
}

// ---------------------------------------------------------------------------
group('Money: the precision asymmetry between creating and reading a payment');

// Creating a payment echoes "49.99". Reading it back returns "49.99000000".
// A string compare of those is false every single time.
check('49.99000000 equals 49.99', NoHoldPayMoney::cmp('49.99000000', '49.99'), 0);
check('50 is greater than 49.99', NoHoldPayMoney::cmp('50', '49.99'), 1);
check('49.98 is less than 49.99', NoHoldPayMoney::cmp('49.98', '49.99'), -1);
check('trailing zeros do not change order', NoHoldPayMoney::cmp('0.10000000', '0.1'), 0);
check('large values do not overflow', NoHoldPayMoney::cmp('99999999999999999999.5', '99999999999999999999.4'), 1);
check('zero equals padded zero', NoHoldPayMoney::cmp('0', '0.00000000'), 0);

group('Money: malformed input never throws');

// On PHP 8 bccomp() raises a ValueError for a malformed operand. An uncaught
// throw inside the callback becomes an HTTP 500, which the platform reads as
// retryable, so a permanently bad payload would be redelivered for the full
// retry window against a request that can never succeed.
foreach (array(' 49.99', '49,99', '', 'abc', '-1', '1e5', '49.', '.99', '+1') as $bad) {
    check('rejects ' . var_export($bad, true), NoHoldPayMoney::cmp($bad, '1.00'), null);
}
check('rejects a non-string', NoHoldPayMoney::cmp(49.99, '49.99'), null);
falsy('isAmount rejects a float', NoHoldPayMoney::isAmount(49.99));
truthy('isAmount accepts an integer string', NoHoldPayMoney::isAmount('15000'));

group('Money: the bcmath path and the fallback agree');

$corpus = array('0', '0.1', '1', '1.00000001', '49.99', '49.99000000', '100', '15000',
    '0.00000001', '999999999.99999999', '12345678901234567890.12345678');
$mismatches = 0;
foreach ($corpus as $a) {
    foreach ($corpus as $b) {
        $viaFallback = callPrivate('NoHoldPayMoney', 'compareStrings', array($a, $b));
        if (function_exists('bccomp')) {
            $viaBc = bccomp($a, $b, NoHoldPayMoney::SCALE);
            if ($viaFallback !== $viaBc) {
                $mismatches++;
                echo "       divergence: " . $a . " vs " . $b . " -> fallback " . $viaFallback . ", bcmath " . $viaBc . "\n";
            }
        }
    }
}
check('fallback matches bcmath across ' . (count($corpus) * count($corpus)) . ' pairs', $mismatches, 0);
echo '  note bcmath ' . (function_exists('bccomp') ? 'IS' : 'is NOT') . " loaded in this run\n";

group('Money: normalising whatever WHMCS hands over');

check('a clean string passes through', NoHoldPayMoney::toAmountString('49.99'), '49.99');
check('a float keeps its value', NoHoldPayMoney::toAmountString(49.99), '49.99');
// A non-fractional currency must not acquire two decimals, and must not be
// scaled. Guessing 2 decimals for JPY is a clean factor-of-100 error.
check('a whole number stays whole', NoHoldPayMoney::toAmountString(15000.0), '15000');
check('a JPY string is untouched', NoHoldPayMoney::toAmountString('15000'), '15000');
check('zero normalises', NoHoldPayMoney::toAmountString(0), '0');
check('a negative is refused', NoHoldPayMoney::toAmountString(-5), null);
check('nonsense is refused', NoHoldPayMoney::toAmountString('abc'), null);

// ---------------------------------------------------------------------------
group('Webhook: secret rotation sends more than one signature');

$secretOld = 'old-secret-value';
$secretNew = 'new-secret-value';
$body      = '{"id":"evt_1","event":"payment.confirmed","data":{"payment_id":"p1"}}';
$now       = 1750000000;

$sigOld = hash_hmac('sha256', $now . '.' . $body, $secretOld);
$sigNew = hash_hmac('sha256', $now . '.' . $body, $secretNew);

// During a rotation the header carries both. A parser that takes the first match
// rejects every delivery for the whole window, because the first value may be
// signed with the secret the merchant has already replaced.
$rotating = 't=' . $now . ',v1=' . $sigOld . ',v1=' . $sigNew;
check('accepts when only the SECOND signature matches',
    NoHoldPayWebhook::failureReason($body, $rotating, $secretNew, 300, $now), '');
check('accepts when only the first signature matches',
    NoHoldPayWebhook::failureReason($body, $rotating, $secretOld, 300, $now), '');

$bare = 't=' . $now . ',v1=' . $sigOld . ',' . $sigNew;
check('accepts the bare continuation header shape',
    NoHoldPayWebhook::failureReason($body, $bare, $secretNew, 300, $now), '');

$parsed = NoHoldPayWebhook::parseSignatureHeader($rotating);
check('parses the timestamp', $parsed['t'], (string) $now);
check('collects every candidate signature', count($parsed['v1']), 2);

group('Webhook: every failure has its own reason');

check('unconfigured secret', NoHoldPayWebhook::failureReason($body, $rotating, '', 300, $now), 'no_secret');
check('missing header', NoHoldPayWebhook::failureReason($body, '', $secretNew, 300, $now), 'no_signature_header');
check('empty body', NoHoldPayWebhook::failureReason('', $rotating, $secretNew, 300, $now), 'empty_body');
check('malformed header', NoHoldPayWebhook::failureReason($body, 'garbage', $secretNew, 300, $now), 'malformed_header');
check('wrong secret', NoHoldPayWebhook::failureReason($body, $rotating, 'other', 300, $now),
    'signature_mismatch:bodylen=' . strlen($body));

group('Webhook: clock skew');

// A production incident on a sibling integration was a server clock 331 seconds
// out of sync against a 300 second window. The reason string is what made that
// diagnosable, and the status is what let the delivery survive until NTP was fixed.
check('inside the window passes',
    NoHoldPayWebhook::failureReason($body, 't=' . ($now - 299) . ',v1=' . hash_hmac('sha256', ($now - 299) . '.' . $body, $secretNew), $secretNew, 300, $now), '');
check('outside the window names the drift',
    NoHoldPayWebhook::failureReason($body, 't=' . ($now - 400) . ',v1=' . hash_hmac('sha256', ($now - 400) . '.' . $body, $secretNew), $secretNew, 300, $now),
    'timestamp_skew:400s');
check('a clock ahead is caught too',
    NoHoldPayWebhook::failureReason($body, 't=' . ($now + 400) . ',v1=' . hash_hmac('sha256', ($now + 400) . '.' . $body, $secretNew), $secretNew, 300, $now),
    'timestamp_skew:400s');

check('tolerance floor is enforced', NoHoldPayWebhook::normaliseTolerance(5), 300);
check('tolerance ceiling is enforced', NoHoldPayWebhook::normaliseTolerance(86400), 900);
check('a sane tolerance is kept', NoHoldPayWebhook::normaliseTolerance(600), 600);

group('Webhook: recoverable failures must not exhaust the delivery');

// Any 4xx other than 408, 425 or 429 marks the delivery exhausted on the FIRST
// attempt. So the question per failure is not whose fault it is, but whether the
// same delivery could succeed later. Anything a merchant can still fix must
// survive, because the alternative is discarding a real payment.
check('clock skew is retryable', NoHoldPayWebhook::statusForReason('timestamp_skew:400s'), 408);
check('missing secret is retryable', NoHoldPayWebhook::statusForReason('no_secret'), 500);
// A mistyped or half-rotated secret is far more common than a forgery, and a
// forger gaining nine pointless retries costs nothing.
check('a signature mismatch is retryable', NoHoldPayWebhook::statusForReason('signature_mismatch:bodylen=10'), 500);
check('an empty body is retryable', NoHoldPayWebhook::statusForReason('empty_body'), 500);
// A genuine delivery always carries a well-formed header, so these mean a
// scanner rather than a payment.
check('a missing header is permanent', NoHoldPayWebhook::statusForReason('no_signature_header'), 401);
check('a malformed header is permanent', NoHoldPayWebhook::statusForReason('malformed_header'), 401);

group('Webhook: hostile headers never throw or accept');

$sigOldTime = hash_hmac('sha256', ($now - 10) . '.' . $body, $secretNew);

// expectation => header. None of these may throw, whatever they are.
$hostileHeaders = array(
    'refused' => array(
        't=,v1=',
        't=abc,v1=' . $sigNew,
        't=-1,v1=' . $sigNew,
        't=' . $now,
        'v1=' . $sigNew,
        't=' . $now . ',v1=',
        't=' . $now . ',v1=zzzz',
        str_repeat('v1=deadbeef,', 500),
        "t=\xE2\x82\xAC,v1=" . $sigNew,
        // The dangerous duplicate: the LAST t wins, so a signature computed over
        // the FIRST one must not be accepted against it.
        't=' . ($now - 10) . ',t=' . $now . ',v1=' . $sigOldTime,
    ),
    'accepted' => array(
        // Hex is compared case-insensitively, so this is a genuine delivery.
        't=' . $now . ',v1=' . strtoupper($sigNew),
        // A duplicated t is harmless as long as the signature matches whichever
        // value wins, which is exactly what is asserted here.
        't=' . ($now - 10) . ',t=' . $now . ',v1=' . $sigNew,
    ),
);

foreach ($hostileHeaders as $expected => $headers) {
    foreach ($headers as $hostile) {
        $reason = NoHoldPayWebhook::failureReason($body, $hostile, $secretNew, 300, $now);
        check('header ' . substr(var_export($hostile, true), 0, 40),
            $reason === '' ? 'accepted' : 'refused', $expected);
    }
}

// ---------------------------------------------------------------------------
group('Url: the public-host policy mirror');

foreach (array(
    'http://localhost/x', 'http://localhost:8080/x', 'https://store.local/x',
    'https://shop.test/x', 'http://127.0.0.1/x', 'http://10.0.0.1/x',
    'http://192.168.1.10/x', 'http://172.16.0.1/x', 'http://169.254.169.254/x',
    'http://[::1]/x', 'http://intranet/x', 'ftp://store.example.com/x', '',
) as $bad) {
    falsy('refuses ' . var_export($bad, true), NoHoldPayUrl::isPublic($bad));
}

// Note .example, .test, .local and .invalid are reserved by RFC 2606 and are
// refused above, so a public fixture must not use one as its TLD.
foreach (array('https://store.example.com/x', 'http://shop.co.uk/x', 'https://a.b.c.hosting.net/x') as $good) {
    // The mirror is a subset of the platform's check, which also resolves DNS,
    // so these assertions are one-directional on purpose: passing here does not
    // promise the platform will accept it.
    truthy('accepts ' . $good, NoHoldPayUrl::isPublic($good));
}

// ---------------------------------------------------------------------------
group('Api: the description is capped in BYTES, not characters');

// The platform counts bytes and rejects the whole create call past the limit. A
// character cap wrongly passes a short store name written in a multibyte script.
//
// Both implementations are exercised on every run: the mbstring one when the
// extension is present, and the fallback always, because mbstring is only a
// RECOMMENDED WHMCS extension and the fallback is live code on real installs.
$implementations = array('capBytes' => function ($v, $m) { return NoHoldPayApi::capBytes($v, $m); });
$implementations['fallback'] = function ($v, $m) { return callPrivate('NoHoldPayApi', 'capBytesWithoutMbstring', array($v, $m)); };

foreach ($implementations as $name => $cap) {
    $japanese = str_repeat("\xE3\x81\x82", 100); // 100 characters, 300 bytes
    $capped   = $cap($japanese, 200);
    truthy($name . ': stays within the byte budget', strlen($capped) <= 200);
    // preg_match with the /u modifier fails on invalid UTF-8, so validity can be
    // asserted without mbstring being loaded.
    check($name . ': output is still valid UTF-8', preg_match('//u', $capped), 1);
    check($name . ': a short string is untouched', $cap('Invoice 42', 200), 'Invoice 42');
    check($name . ': an exact fit is untouched', $cap(str_repeat('a', 200), 200), str_repeat('a', 200));

    // Cut lands INSIDE a character: the partial character must go.
    check($name . ': a character straddling the boundary is dropped whole',
        $cap(str_repeat('a', 199) . "\xE3\x81\x82", 200), str_repeat('a', 199));

    // Cut lands exactly ON a boundary: the character fitted, so it must be KEPT.
    // Walking back unconditionally here would silently drop a whole character.
    check($name . ': a character that fits exactly is kept',
        $cap(str_repeat('a', 197) . "\xE3\x81\x82" . 'zz', 200), str_repeat('a', 197) . "\xE3\x81\x82");

    // 2-byte and 4-byte sequences, both straddling.
    check($name . ': a 2-byte character straddling is dropped',
        $cap(str_repeat('a', 9) . "\xC3\xA9", 10), str_repeat('a', 9));
    check($name . ': a 4-byte character straddling is dropped',
        $cap(str_repeat('a', 8) . "\xF0\x9F\x92\xB0", 10), str_repeat('a', 8));
}

group('Api: the key prefix decides the mode');

check('test key', NoHoldPayApi::mode(array('nhpApiKey' => 'pk_test_abc')), 'test');
check('live key', NoHoldPayApi::mode(array('nhpApiKey' => 'pk_live_abc')), 'live');
check('no key', NoHoldPayApi::mode(array()), 'unknown');
check('a base url default is supplied', NoHoldPayApi::baseUrl(array()), NoHoldPayApi::DEFAULT_BASE_URL);
check('a trailing slash is trimmed', NoHoldPayApi::baseUrl(array('nhpApiUrl' => 'https://x.test/')), 'https://x.test');

// ---------------------------------------------------------------------------
group('Events: routing is keyed on the event, never on the status');

// The expected routing table is written out in full rather than derived from the
// code, so this pins BOTH the event names against the platform's documented set
// AND the action chosen for each. Deriving the expectation from known() would
// assert only that the code agrees with itself.
$expectedRoutes = array(
    'payment.awaiting'          => NoHoldPayEvents::ACTION_LOG,
    'payment.detected'          => NoHoldPayEvents::ACTION_LOG,
    'payment.confirming'        => NoHoldPayEvents::ACTION_LOG,
    'payment.confirmed'         => NoHoldPayEvents::ACTION_SETTLE,
    // Reports its status as "confirmed", so a status-keyed switch would run the
    // credit path twice for one order. Also carries no amount, so a webhook-only
    // amount check would fail open on exactly the event where the amount differs.
    'payment.overpaid'          => NoHoldPayEvents::ACTION_SETTLE,
    'payment.underpaid'         => NoHoldPayEvents::ACTION_LOG,
    'payment.expired_underpaid' => NoHoldPayEvents::ACTION_LOG,
    // Deliberately not terminal: a transaction inside the chain's late-grace
    // window revives an expired payment, so closing the invoice would strand it.
    'payment.expired'           => NoHoldPayEvents::ACTION_LOG,
    'payment.expired_reorged'   => NoHoldPayEvents::ACTION_REVERSAL,
    'payment.cancelled'         => NoHoldPayEvents::ACTION_TERMINAL,
    'payment.failed'            => NoHoldPayEvents::ACTION_TERMINAL,
    'payment.refund_requested'  => NoHoldPayEvents::ACTION_LOG,
    'payment.refunded'          => NoHoldPayEvents::ACTION_LOG,
);

check('the platform emits 13 payment events and all are routed', count(NoHoldPayEvents::known()), 13);
check('no event is routed that the platform does not emit',
    array_diff(NoHoldPayEvents::known(), array_keys($expectedRoutes)), array());

foreach ($expectedRoutes as $event => $expected) {
    check($event . ' routes to ' . $expected, NoHoldPayEvents::actionFor($event), $expected);
}

check('an unknown event is ignored', NoHoldPayEvents::actionFor('payment.invented'), NoHoldPayEvents::ACTION_IGNORE);

// Events that mean an already-credited payment has dropped below the invoice.
truthy('underpaid can unwind a credit', NoHoldPayEvents::unwindsCredit('payment.underpaid'));
truthy('expired_underpaid can unwind a credit', NoHoldPayEvents::unwindsCredit('payment.expired_underpaid'));
truthy('refunded can unwind a credit', NoHoldPayEvents::unwindsCredit('payment.refunded'));
falsy('confirmed does not unwind a credit', NoHoldPayEvents::unwindsCredit('payment.confirmed'));

group('Events: the transaction reference lives at two different levels');

// A webhook payload carries tx_hash at the top of its data object; the payment
// object returned by the API carries a transactions list instead.
check('reads a webhook-shaped payload',
    NoHoldPayEvents::transactionHash(array('tx_hash' => '0xabc')), '0xabc');
check('reads an API-shaped payment',
    NoHoldPayEvents::transactionHash(array('transactions' => array(array('tx_hash' => '0xdef')))), '0xdef');
check('tolerates neither shape', NoHoldPayEvents::transactionHash(array()), '');
check('tolerates a malformed transactions list',
    NoHoldPayEvents::transactionHash(array('transactions' => array('nonsense', array()))), '');

group('Events: reading the wire safely');

check('a missing key reads empty', NoHoldPayEvents::wireString(array(), 'x'), '');
check('a null reads empty', NoHoldPayEvents::wireString(array('x' => null), 'x'), '');
check('an array reads empty', NoHoldPayEvents::wireString(array('x' => array(1)), 'x'), '');
check('a scalar reads through', NoHoldPayEvents::wireString(array('x' => ' abc '), 'x'), 'abc');

// ---------------------------------------------------------------------------
group('Verify: the four verdicts');

$row = array(
    'order_id'        => 'whmcs-42',
    'quoted_amount'   => '49.99',
    'quoted_currency' => 'USD',
    'mode'            => 'live',
);
$confirmed = array(
    'status'        => 'confirmed',
    'order_id'      => 'whmcs-42',
    'fiat_amount'   => '49.99000000',
    'fiat_currency' => 'USD',
);

check('a matching payment settles',
    NoHoldPayVerify::verdict(array('ok' => true, 'status' => 200, 'data' => $confirmed), $row, 'live'),
    NoHoldPayVerify::OK);

check('an unreachable API is retryable',
    NoHoldPayVerify::verdict(array('ok' => false, 'status' => 0, 'code' => 'TRANSPORT_ERROR'), $row, 'live'),
    NoHoldPayVerify::TRANSIENT);
check('a rate limit is retryable',
    NoHoldPayVerify::verdict(array('ok' => false, 'status' => 429, 'code' => 'RATE_LIMITED'), $row, 'live'),
    NoHoldPayVerify::TRANSIENT);
check('an upstream error is retryable',
    NoHoldPayVerify::verdict(array('ok' => false, 'status' => 503, 'code' => 'X'), $row, 'live'),
    NoHoldPayVerify::TRANSIENT);
check('a payment still in flight is retryable',
    NoHoldPayVerify::verdict(array('ok' => true, 'status' => 200, 'data' => array('status' => 'confirming')), $row, 'live'),
    NoHoldPayVerify::TRANSIENT);

check('a bad key is a configuration fault',
    NoHoldPayVerify::verdict(array('ok' => false, 'status' => 401, 'code' => 'UNAUTHORIZED'), $row, 'live'),
    NoHoldPayVerify::CONFIG);

// Swapping a test key for a live one while test payments are open makes every
// one of them 404. Reported separately so the note can name the real cause.
check('a mode swap is named',
    NoHoldPayVerify::verdict(array('ok' => false, 'status' => 404, 'code' => 'NOT_FOUND'), array('mode' => 'test') + $row, 'live'),
    NoHoldPayVerify::MODE_MISMATCH);
check('a 404 in the same mode is just a configuration fault',
    NoHoldPayVerify::verdict(array('ok' => false, 'status' => 404, 'code' => 'NOT_FOUND'), $row, 'live'),
    NoHoldPayVerify::CONFIG);

// An integer cast here would be catastrophic: (int) "whmcs-42" is 0, so a cast
// comparison against a cast invoice id collapses to 0 === 0 and passes.
check('(int) on an order reference really does collapse to zero', (int) 'whmcs-42', 0);
check('a foreign order reference is a mismatch',
    NoHoldPayVerify::verdict(array('ok' => true, 'status' => 200, 'data' => array('order_id' => 'whmcs-99') + $confirmed), $row, 'live'),
    NoHoldPayVerify::MISMATCH);
check('a different currency is a mismatch',
    NoHoldPayVerify::verdict(array('ok' => true, 'status' => 200, 'data' => array('fiat_currency' => 'EUR') + $confirmed), $row, 'live'),
    NoHoldPayVerify::MISMATCH);
check('less than we quoted is a mismatch',
    NoHoldPayVerify::verdict(array('ok' => true, 'status' => 200, 'data' => array('fiat_amount' => '40.00') + $confirmed), $row, 'live'),
    NoHoldPayVerify::MISMATCH);
check('an unresolved terminal state is a mismatch',
    NoHoldPayVerify::verdict(array('ok' => true, 'status' => 200, 'data' => array('status' => 'expired') + $confirmed), $row, 'live'),
    NoHoldPayVerify::MISMATCH);

// Only a transient verdict may be retried. If a configuration fault also retried,
// a wrong-key install would hammer the endpoint to exhaustion in silence.
truthy('only transient retries', NoHoldPayVerify::isRetryable(NoHoldPayVerify::TRANSIENT));
foreach (array(NoHoldPayVerify::CONFIG, NoHoldPayVerify::MISMATCH, NoHoldPayVerify::MODE_MISMATCH, NoHoldPayVerify::OK) as $verdict) {
    falsy($verdict . ' does not retry', NoHoldPayVerify::isRetryable($verdict));
}

// ---------------------------------------------------------------------------
group('Credit: what to credit, per settlement shape');

$quoteRow = array('quoted_amount' => '49.99', 'quoted_currency' => 'USD');

$full = NoHoldPayCredit::resolve(array('status' => 'confirmed', 'fiat_amount' => '49.99000000', 'confirmation_type' => 'full'), $quoteRow, 'payment.confirmed');
check('an exact payment credits the quote', $full['amount'], '49.99');
truthy('an exact payment closes the invoice', $full['credit']);
check('an exact payment is reported as full', $full['outcome'], NoHoldPayCredit::FULL);

// A tolerance confirmation leaves the quoted amount unchanged, so this is the
// only figure that can close the invoice. Crediting less would leave a residual
// balance, so the invoice would never close and never provision.
$tolerance = NoHoldPayCredit::resolve(array('status' => 'confirmed', 'fiat_amount' => '49.99000000', 'confirmation_type' => 'tolerance'), $quoteRow, 'payment.confirmed');
truthy('a tolerance confirmation still closes the invoice', $tolerance['credit']);
check('a tolerance confirmation credits the quote', $tolerance['amount'], '49.99');
truthy('a tolerance confirmation says so in the note', strpos($tolerance['note'], 'tolerance') !== false);

// The field is nullable on the payment object, and an absent value on a payment
// that already passed verification carries no evidence of a shortfall.
$absent = NoHoldPayCredit::resolve(array('status' => 'confirmed', 'fiat_amount' => '49.99000000'), $quoteRow, 'payment.confirmed');
truthy('an absent confirmation type still closes the invoice', $absent['credit']);

// A merchant may accept ANY shortfall. Crediting the quote would mark the invoice
// paid for money that was never received and fire provisioning on it.
$manual = NoHoldPayCredit::resolve(array('status' => 'confirmed', 'fiat_amount' => '49.99000000', 'confirmation_type' => 'manual', 'display_shortfall' => '0.004 BTC'), $quoteRow, 'payment.confirmed');
falsy('a manually accepted shortfall does NOT credit', $manual['credit']);
check('a manually accepted shortfall has no amount', $manual['amount'], null);
check('a manually accepted shortfall is held for review', $manual['outcome'], NoHoldPayCredit::MANUAL_REVIEW);

// An ALLOWLIST, not a blocklist. A blocklist would credit the full quote for any
// confirmation kind the platform introduces later, sight unseen.
$unknown = NoHoldPayCredit::resolve(array('status' => 'confirmed', 'fiat_amount' => '49.99000000', 'confirmation_type' => 'partial_settlement_v2'), $quoteRow, 'payment.confirmed');
falsy('an unrecognised confirmation type does NOT credit', $unknown['credit']);
check('an unrecognised confirmation type is held for review', $unknown['outcome'], NoHoldPayCredit::MANUAL_REVIEW);

// The surplus stays in the merchant's own wallet. Crediting it would make WHMCS
// mint account credit the customer could spend on real services. Detected by the
// EVENT: the payment object reports the amount INVOICED, not the amount received,
// so an amount comparison could never see a surplus.
$over = NoHoldPayCredit::resolve(array('status' => 'confirmed', 'fiat_amount' => '49.99000000', 'confirmation_type' => 'full'), $quoteRow, 'payment.overpaid');
truthy('an overpayment still closes the invoice', $over['credit']);
check('an overpayment credits only the quote', $over['amount'], '49.99');
check('an overpayment is reported as such', $over['outcome'], NoHoldPayCredit::OVERPAID);

// Unreachable in practice, because a row cannot be written without a quote. The
// alternative to refusing is passing an empty amount, which WHMCS reads as the
// "full balance due" sentinel and would close the invoice for whatever it owes.
foreach (array('', 'abc', null) as $bad) {
    $blank = NoHoldPayCredit::resolve(
        array('status' => 'confirmed', 'fiat_amount' => '49.99000000', 'confirmation_type' => 'full'),
        array('quoted_amount' => $bad, 'quoted_currency' => 'USD'),
        'payment.confirmed'
    );
    falsy('a quote of ' . var_export($bad, true) . ' refuses to credit', $blank['credit']);
    check('a quote of ' . var_export($bad, true) . ' passes no amount', $blank['amount'], null);
}

// Keyed on the payment, not on a delivery. Envelope ids differ per event, so a
// transaction id built from one would be different for every delivery.
check('the transaction id is derived from the payment',
    NoHoldPayCredit::transactionId('7f89208c-a99a-435a-b248-fa983c5b6a5e'),
    'nhp_7f89208c-a99a-435a-b248-fa983c5b6a5e');

// ---------------------------------------------------------------------------
group('Order references: the recovery family pattern');

// The platform search is a substring match across several fields, so results have
// to be narrowed to this install's own reference family before any is trusted.
// Searching for invoice 123 also returns invoice 1234.
//
// The family carries a per-install token because an invoice id is NOT unique
// across installs: two WHMCS stores sharing one API key both number an invoice
// 42, and without the token one store's recovery could adopt the other's payment.
$family  = 'whmcs-a1b2c3d4-123';
$pattern = '/^' . preg_quote($family, '/') . '(-\d+)?$/';
truthy('matches the base reference', preg_match($pattern, $family));
truthy('matches a re-quoted reference', preg_match($pattern, $family . '-2'));
falsy('does not match a different invoice', preg_match($pattern, 'whmcs-a1b2c3d4-1234'));
falsy('does not match another install', preg_match($pattern, 'whmcs-99887766-123'));
falsy('does not match a prefixed lookalike', preg_match($pattern, 'shop-' . $family));

// ---------------------------------------------------------------------------
group('Url: what may be linked to, and where a key may be sent');

// Escaping a javascript: href makes it harmless to the markup and perfectly
// functional when clicked, so the scheme is checked as well as escaped.
foreach (array('javascript:alert(1)', 'data:text/html,x', 'vbscript:x', 'file:///etc/passwd', '//evil.test/x', '') as $bad) {
    falsy('refuses to link to ' . var_export($bad, true), NoHoldPayUrl::isHttpUrl($bad));
}
truthy('links to https', NoHoldPayUrl::isHttpUrl('https://pay.example.com/x'));
truthy('links to http', NoHoldPayUrl::isHttpUrl('http://pay.example.com/x'));

// A live key travels on every call, so plaintext is allowed only where the host
// is not publicly reachable - the self-hosted-on-a-private-network case.
truthy('https to a public host is fine', NoHoldPayUrl::isSafeApiBase('https://api.example.com'));
falsy('http to a public host is refused', NoHoldPayUrl::isSafeApiBase('http://api.example.com'));
truthy('http to localhost is fine', NoHoldPayUrl::isSafeApiBase('http://localhost:8080'));
truthy('http to a private address is fine', NoHoldPayUrl::isSafeApiBase('http://10.1.2.3:8080'));
falsy('a non-http scheme is refused', NoHoldPayUrl::isSafeApiBase('ftp://api.example.com'));

// An unsafe override is ignored rather than obeyed, so a mistyped or tampered
// setting degrades to the correct endpoint instead of leaking the key.
check('an unsafe override falls back to the default',
    NoHoldPayApi::baseUrl(array('nhpApiUrl' => 'http://api.example.com')), NoHoldPayApi::DEFAULT_BASE_URL);
check('a safe override is honoured',
    NoHoldPayApi::baseUrl(array('nhpApiUrl' => 'https://self.hosted.example.com/')), 'https://self.hosted.example.com');

// ---------------------------------------------------------------------------
echo "\n";
echo str_repeat('-', 60) . "\n";
echo 'PHP ' . PHP_VERSION . ' | bcmath ' . (function_exists('bccomp') ? 'on' : 'off')
    . ' | mbstring ' . (function_exists('mb_strcut') ? 'on' : 'off') . "\n";
echo $GLOBALS['nhp_pass'] . ' passed, ' . $GLOBALS['nhp_fail'] . " failed\n";

exit($GLOBALS['nhp_fail'] === 0 ? 0 : 1);
