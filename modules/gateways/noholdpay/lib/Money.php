<?php
/**
 * Decimal-safe money comparison.
 *
 * Two independent reasons this cannot use PHP arithmetic:
 *
 * 1. The Merchant API serialises the same value at different precision depending
 *    on the endpoint. Creating a payment echoes "49.99"; reading it back returns
 *    "49.99000000" (a NUMERIC(20,8) cast). String equality is therefore false
 *    100% of the time, and a float compare is true *usually*, which is worse.
 *
 * 2. bcmath is only a RECOMMENDED WHMCS extension, not a required one, so the
 *    pure-string fallback below is a live money-path branch on real installs and
 *    not a courtesy. Never remove the function_exists guard.
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

class NoHoldPayMoney
{
    /** The API cannot emit more than 8 decimals, so comparing deeper is meaningless. */
    const SCALE = 8;

    /**
     * A non-negative decimal string, and nothing else.
     *
     * Callers must gate on this before comparing. On PHP 8 bccomp() throws a
     * ValueError for a malformed operand, and an uncaught throw inside the
     * callback becomes an HTTP 500, which the platform reads as retryable - so a
     * permanently malformed payload would be redelivered for the full retry
     * window against a request that can never succeed.
     */
    public static function isAmount($value)
    {
        return is_string($value) && preg_match('/^[0-9]+(\.[0-9]+)?$/', $value) === 1;
    }

    /**
     * Compare two non-negative decimal strings.
     *
     * @return int|null -1, 0, 1, or null when either operand is not a valid
     *                  amount. Callers treat null as a mismatch, never as equal.
     */
    public static function cmp($a, $b)
    {
        if (!self::isAmount($a) || !self::isAmount($b)) {
            return null;
        }

        if (function_exists('bccomp')) {
            return bccomp($a, $b, self::SCALE);
        }

        return self::compareStrings($a, $b);
    }

    /**
     * Zero-pad both operands to a common width and compare lexically. Correct for
     * non-negative decimals of any magnitude, with no float or integer overflow.
     *
     * Both operands are first truncated to the same scale bccomp uses, so the two
     * implementations cannot disagree. Without that, one install with bcmath and
     * one without could reach opposite conclusions about the same pair of amounts.
     */
    private static function compareStrings($a, $b)
    {
        $a = self::truncate($a);
        $b = self::truncate($b);

        $pa = explode('.', $a, 2);
        $pb = explode('.', $b, 2);

        $intA = ltrim($pa[0], '0');
        $intB = ltrim($pb[0], '0');
        if ($intA === '') {
            $intA = '0';
        }
        if ($intB === '') {
            $intB = '0';
        }

        $fracA = isset($pa[1]) ? $pa[1] : '';
        $fracB = isset($pb[1]) ? $pb[1] : '';

        $intWidth = max(strlen($intA), strlen($intB));
        $intA = str_pad($intA, $intWidth, '0', STR_PAD_LEFT);
        $intB = str_pad($intB, $intWidth, '0', STR_PAD_LEFT);

        $fracWidth = max(strlen($fracA), strlen($fracB));
        $fracA = str_pad($fracA, $fracWidth, '0');
        $fracB = str_pad($fracB, $fracWidth, '0');

        $result = strcmp($intA . '.' . $fracA, $intB . '.' . $fracB);

        return ($result < 0) ? -1 : (($result > 0) ? 1 : 0);
    }

    /** Drop digits past the comparison scale, exactly as bccomp does. */
    private static function truncate($value)
    {
        $dot = strpos($value, '.');
        if ($dot === false) {
            return $value;
        }

        return substr($value, 0, $dot + 1 + self::SCALE);
    }

    /**
     * Normalise whatever WHMCS handed us into a decimal string, without arithmetic
     * and without needing to know the currency's decimal count.
     *
     * WHMCS types the invoice amount as float in its own documentation, and
     * (string)$float is governed by the precision ini setting, so a cast is not
     * safe. sprintf at a fixed scale is locale-independent and stable.
     *
     * The scale is deliberately NOT derived from the currency. WHMCS supports
     * non-fractional currencies (JPY, KRW, HUF, ISK, CLP) and guessing two
     * decimals for one of those is a clean 100x error, but there is also no
     * documented, licence-free way to read a currency's decimal count back. So
     * the value is formatted at the API's own maximum scale and the meaningless
     * tail is trimmed: "49.99" stays "49.99" and 15000 stays "15000", with no
     * assumption about either currency.
     */
    public static function toAmountString($value)
    {
        if (is_string($value)) {
            $trimmed = trim($value);
            if (self::isAmount($trimmed)) {
                return $trimmed;
            }
        }

        if (!is_numeric($value) || $value < 0) {
            return null;
        }

        $formatted = sprintf('%.' . self::SCALE . 'F', $value);

        if (strpos($formatted, '.') !== false) {
            $formatted = rtrim($formatted, '0');
            $formatted = rtrim($formatted, '.');
        }
        if ($formatted === '' || $formatted === '-0') {
            $formatted = '0';
        }

        return self::isAmount($formatted) ? $formatted : null;
    }
}
