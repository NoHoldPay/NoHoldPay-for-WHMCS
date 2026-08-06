<?php
/**
 * Webhook signature verification.
 *
 * Header: X-Webhook-Signature: t=<unix>,v1=<hex>[,v1=<hex>...]
 * Signature: HMAC-SHA256(secret, "<t>.<raw_body>")
 *
 * Two properties are easy to get wrong and both are load-bearing:
 *
 * - The signature covers the RAW BYTES. Decoding and re-encoding the JSON
 *   produces a different string and every check fails, so the caller must read
 *   php://input exactly once and hand those bytes here untouched.
 *
 * - During a secret rotation the header carries MORE THAN ONE v1 value. A parser
 *   that takes the first match rejects every delivery for the whole rotation
 *   window, because the first value may be signed with the secret the merchant
 *   has already replaced. Every candidate is tried.
 *
 * Verification returns a machine-readable REASON rather than a bool. The reason
 * leads the HTTP response body so it is visible in the NoHoldPay dashboard's
 * delivery view without the merchant needing to find a log file. A production
 * incident on the OpenCart plugin turned out to be a server clock 331 seconds
 * out of sync, and the reason string is what made that diagnosable in minutes.
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

class NoHoldPayWebhook
{
    const DEFAULT_TOLERANCE = 300;
    const MIN_TOLERANCE     = 60;

    /**
     * Widening the window weakens replay protection, so it is bounded on both
     * sides. Without a ceiling the path of least resistance when NTP drifts is to
     * keep raising it rather than fix the clock.
     */
    const MAX_TOLERANCE = 900;

    /** Bigger than any legitimate delivery; rejected before any hashing work. */
    const MAX_BODY_BYTES = 262144;

    /**
     * @return string '' when the delivery verifies, else one of:
     *                no_secret | no_signature_header | empty_body | malformed_header |
     *                timestamp_skew:<n>s | signature_mismatch:bodylen=<n>
     *
     * $now is injected so the skew branch is testable without touching the clock.
     */
    public static function failureReason($rawBody, $signatureHeader, $secret, $tolerance = null, $now = null)
    {
        $secret = is_string($secret) ? trim($secret) : '';
        if ($secret === '') {
            return 'no_secret';
        }

        $signatureHeader = is_string($signatureHeader) ? trim($signatureHeader) : '';
        if ($signatureHeader === '') {
            return 'no_signature_header';
        }

        if (!is_string($rawBody) || $rawBody === '') {
            return 'empty_body';
        }

        $parsed = self::parseSignatureHeader($signatureHeader);
        if ($parsed['t'] === null || !ctype_digit($parsed['t']) || !$parsed['v1']) {
            return 'malformed_header';
        }

        $now  = ($now === null) ? time() : (int) $now;
        $skew = abs($now - (int) $parsed['t']);
        if ($skew > self::normaliseTolerance($tolerance)) {
            return 'timestamp_skew:' . $skew . 's';
        }

        $expected = hash_hmac('sha256', $parsed['t'] . '.' . $rawBody, $secret);

        foreach ($parsed['v1'] as $candidate) {
            $candidate = strtolower(trim($candidate));
            if ($candidate !== '' && hash_equals($expected, $candidate)) {
                return '';
            }
        }

        return 'signature_mismatch:bodylen=' . strlen($rawBody);
    }

    public static function normaliseTolerance($tolerance)
    {
        $tolerance = (int) $tolerance;
        if ($tolerance < self::MIN_TOLERANCE) {
            return self::DEFAULT_TOLERANCE;
        }
        if ($tolerance > self::MAX_TOLERANCE) {
            return self::MAX_TOLERANCE;
        }

        return $tolerance;
    }

    /**
     * Accepts both shapes a rotation can produce: repeated keys
     * (t=..,v1=a,v1=b) and a bare continuation (t=..,v1=a,b).
     *
     * @return array{t: ?string, v1: array}
     */
    public static function parseSignatureHeader($header)
    {
        $timestamp  = null;
        $signatures = array();
        $lastKey    = null;

        foreach (explode(',', (string) $header) as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }

            if (strpos($part, '=') !== false) {
                $pair  = explode('=', $part, 2);
                $key   = trim($pair[0]);
                $value = trim($pair[1]);

                if ($key === 't') {
                    $timestamp = $value;
                    $lastKey   = 't';
                } elseif ($key === 'v1') {
                    $signatures[] = $value;
                    $lastKey      = 'v1';
                } else {
                    $lastKey = $key;
                }
            } elseif ($lastKey === 'v1') {
                $signatures[] = $part;
            }
        }

        return array('t' => $timestamp, 'v1' => $signatures);
    }

    /**
     * The HTTP status a verification failure must answer with.
     *
     * The platform marks a delivery exhausted immediately on any 4xx except 408,
     * 425 and 429. So the question for each failure is not "whose fault is this"
     * but "could the same delivery succeed later". Anything a merchant can still
     * fix must survive, because the alternative is a real payment discarded on the
     * first attempt with one line in a log.
     *
     *   no_secret            the merchant is mid-setup. A real delivery landing in
     *                        that window must wait for them, not be thrown away.
     *   signature_mismatch   overwhelmingly a mistyped or half-rotated secret, not
     *                        a forgery. A forger gaining nine pointless retries
     *                        costs nothing; a merchant losing a confirmed payment
     *                        during setup costs them real money.
     *   empty_body           a receive-side condition. A proxy or a truncated
     *                        request can produce it, and the next attempt may not.
     *   timestamp_skew       fixed by syncing the server clock. 408 says exactly
     *                        that: the timestamp is outside the window.
     *
     * Only a caller that is not speaking this protocol at all gets a permanent
     * answer. A genuine delivery always carries a well-formed signature header,
     * so its absence or malformation means a scanner, not a payment.
     */
    public static function statusForReason($reason)
    {
        if (strpos($reason, 'timestamp_skew:') === 0) {
            return 408;
        }

        if ($reason === 'no_secret' || $reason === 'empty_body'
            || strpos($reason, 'signature_mismatch:') === 0) {
            return 500;
        }

        return 401;
    }
}
