<?php
/**
 * Client-side mirror of the Merchant API's public-host policy.
 *
 * The API rejects success_url / cancel_url whose host is localhost, a reserved
 * TLD, or a private / loopback / reserved IP - and that rejection fails the ENTIRE
 * create-payment call, not just the optional field. A WHMCS install on a staging
 * box, a *.local domain or behind split-horizon DNS would otherwise appear to be
 * completely broken rather than merely losing the redirect-back.
 *
 * This is deliberately a SUBSET filter, not a reimplementation. The backend also
 * resolves DNS, which PHP cannot do cheaply or safely here, so a host that passes
 * this check can still be refused upstream. The create path handles that by
 * retrying once with both URLs omitted. The backend stays authoritative.
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

class NoHoldPayUrl
{
    /** Reserved and special-use suffixes that never resolve publicly. */
    private static $privateSuffixes = array('.local', '.localhost', '.test', '.example', '.invalid', '.internal');

    public static function isPublic($url)
    {
        if (!is_string($url)) {
            return false;
        }

        $url = trim($url);
        if ($url === '') {
            return false;
        }

        $parts = parse_url($url);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return false;
        }

        $scheme = strtolower($parts['scheme']);
        if ($scheme !== 'http' && $scheme !== 'https') {
            return false;
        }

        // parse_url keeps the brackets on an IPv6 literal.
        $host = trim(strtolower($parts['host']), '[]');
        if ($host === '' || $host === 'localhost') {
            return false;
        }

        foreach (self::$privateSuffixes as $suffix) {
            if (substr($host, -strlen($suffix)) === $suffix) {
                return false;
            }
        }

        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return (bool) filter_var(
                $host,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
            );
        }

        // A public callback host is a dotted FQDN. A bare hostname is a Docker
        // service name or an intranet box, never something the API can reach.
        return strpos($host, '.') !== false;
    }

    /** Is this a URL we are willing to put in an href or send a key to? */
    public static function isHttpUrl($url)
    {
        if (!is_string($url) || trim($url) === '') {
            return false;
        }

        $scheme = parse_url(trim($url), PHP_URL_SCHEME);
        if (!is_string($scheme)) {
            return false;
        }

        $scheme = strtolower($scheme);

        return $scheme === 'http' || $scheme === 'https';
    }

    /**
     * Is this a safe base URL to send a live API key to?
     *
     * Plaintext is allowed only for a host that is not publicly reachable, which
     * is the self-hosted-on-a-private-network case. Anything on the public
     * internet must be TLS, because the alternative is a live key crossing the
     * network in the clear on every checkout.
     */
    public static function isSafeApiBase($url)
    {
        if (!self::isHttpUrl($url)) {
            return false;
        }

        $scheme = strtolower((string) parse_url(trim($url), PHP_URL_SCHEME));
        if ($scheme === 'https') {
            return true;
        }

        return !self::isPublic($url);
    }

    /**
     * The buyer's own public address, or '' when there is not a usable one.
     *
     * WHMCS passes no client IP to a gateway module, so without this the API
     * records the STORE's address as the payer IP on every invoice.
     *
     * REMOTE_ADDR is preferred whenever it is already a public address. On a
     * directly served store that is the real client and cannot be forged. Only
     * when REMOTE_ADDR is private - which is the one situation where a proxy is
     * demonstrably in front of us - are forwarded headers consulted at all. The
     * naive order (headers first) hands an attacker on a directly served store
     * complete control over the value.
     *
     * NOTE ON TRUST: even the fallback is attacker-influenceable if a proxy does
     * not sanitise what it forwards. This is attribution data of the same grade
     * WHMCS itself records and must never be treated as an authenticated fact.
     * Only a public routable address is sent - a LAN address identifies nobody
     * and the API discards it on read.
     */
    public static function buyerIp()
    {
        $remote = isset($_SERVER['REMOTE_ADDR']) ? trim((string) $_SERVER['REMOTE_ADDR'], " \t[]") : '';
        if ($remote !== '' && self::isPublicIp($remote)) {
            return $remote;
        }

        if ($remote !== '' && !filter_var($remote, FILTER_VALIDATE_IP)) {
            return '';
        }

        // Right to left: the rightmost entry a proxy appended is the closest hop
        // it actually observed, so the first public address walking inward is the
        // best available guess at the real client.
        $candidates = array();
        if (!empty($_SERVER['HTTP_X_FORWARDED_FOR']) && is_string($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $candidates = array_reverse(explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']));
        }
        if (!empty($_SERVER['HTTP_X_REAL_IP']) && is_string($_SERVER['HTTP_X_REAL_IP'])) {
            $candidates[] = $_SERVER['HTTP_X_REAL_IP'];
        }

        foreach ($candidates as $entry) {
            $ip = trim((string) $entry, " \t[]");
            if ($ip !== '' && self::isPublicIp($ip)) {
                return $ip;
            }
        }

        return '';
    }

    private static function isPublicIp($ip)
    {
        return (bool) filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        );
    }
}
