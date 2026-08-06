<?php
/**
 * Merchant API client.
 *
 * Raw cURL on purpose. WHMCS core already autoloads its own Guzzle, and a module
 * that bundles a second copy loses a class-binding race at runtime - fatally, and
 * usually inside the merchant's daily cron rather than anywhere a developer is
 * watching. This module ships zero third-party dependencies.
 *
 * Every call returns the same envelope so callers branch on a stable `code` and
 * never on message text.
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

class NoHoldPayApi
{
    const DEFAULT_BASE_URL = 'https://api.noholdpay.com';
    const TIMEOUT          = 30;
    const CONNECT_TIMEOUT  = 10;

    /** The API measures the payment description in BYTES and rejects the whole call past this. */
    const DESCRIPTION_MAX_BYTES = 200;

    /**
     * The API base, with an admin-supplied override honoured only when it is safe.
     *
     * A live key is sent on every call, so a base URL that is not TLS on a public
     * host would put it on the wire in the clear. An override that fails the check
     * is ignored rather than obeyed, so a mistyped or tampered setting degrades to
     * the correct endpoint instead of leaking.
     */
    public static function baseUrl(array $gatewayParams)
    {
        $url = isset($gatewayParams['nhpApiUrl']) ? trim((string) $gatewayParams['nhpApiUrl']) : '';

        if ($url === '' || !NoHoldPayUrl::isSafeApiBase($url)) {
            return self::DEFAULT_BASE_URL;
        }

        return rtrim($url, '/');
    }

    public static function apiKey(array $gatewayParams)
    {
        return isset($gatewayParams['nhpApiKey']) ? trim((string) $gatewayParams['nhpApiKey']) : '';
    }

    /** The key prefix fixes the mode. There is no separate toggle. */
    public static function mode(array $gatewayParams)
    {
        $key = self::apiKey($gatewayParams);
        if (strpos($key, 'pk_test_') === 0) {
            return 'test';
        }
        if (strpos($key, 'pk_live_') === 0) {
            return 'live';
        }

        return 'unknown';
    }

    public static function createPayment(array $gatewayParams, array $payload)
    {
        return self::request($gatewayParams, 'POST', '/api/v1/payments', $payload);
    }

    public static function getPayment(array $gatewayParams, $paymentId)
    {
        return self::request($gatewayParams, 'GET', '/api/v1/payments/' . rawurlencode((string) $paymentId));
    }

    public static function listPaymentsByQuery(array $gatewayParams, $query)
    {
        return self::request(
            $gatewayParams,
            'GET',
            '/api/v1/payments?per_page=100&q=' . rawurlencode((string) $query)
        );
    }

    public static function getChains(array $gatewayParams)
    {
        return self::request($gatewayParams, 'GET', '/api/v1/chains');
    }

    public static function getFiatCurrencies(array $gatewayParams)
    {
        return self::request($gatewayParams, 'GET', '/api/v1/fiat-currencies');
    }

    /**
     * @return array{ok: bool, status: int, data: mixed, meta: mixed, code: string, message: string}
     */
    public static function request(array $gatewayParams, $method, $path, ?array $body = null)
    {
        $result = array(
            'ok'      => false,
            'status'  => 0,
            'data'    => null,
            'meta'    => null,
            'code'    => '',
            'message' => '',
        );

        $key = self::apiKey($gatewayParams);
        if ($key === '') {
            $result['code']    = 'NO_API_KEY';
            $result['message'] = 'No NoHoldPay API key is configured.';

            return $result;
        }

        $url     = self::baseUrl($gatewayParams) . $path;
        $encoded = ($body === null) ? null : json_encode($body);

        $headers = array(
            'Authorization: Bearer ' . $key,
            'Accept: application/json',
        );
        if ($encoded !== null) {
            $headers[] = 'Content-Type: application/json';
        }

        $ch = curl_init();
        curl_setopt_array($ch, array(
            CURLOPT_URL            => $url,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => self::TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => self::CONNECT_TIMEOUT,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_USERAGENT      => 'noholdpay-whmcs/' . NOHOLDPAY_VERSION,
        ));
        if ($encoded !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $encoded);
        }

        $raw       = curl_exec($ch);
        $status    = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        // The API key and the webhook secret both live in $gatewayParams. Only an
        // explicitly built, scrubbed pair is ever logged - never the params array.
        self::logCall($gatewayParams, $method . ' ' . $path, $encoded, $raw, $status, $curlError);

        if ($raw === false) {
            $result['code']    = 'TRANSPORT_ERROR';
            $result['message'] = 'Could not reach NoHoldPay.';

            return $result;
        }

        $result['status'] = $status;
        $decoded          = json_decode((string) $raw, true);

        if ($status >= 200 && $status < 300) {
            $result['ok']   = true;
            $result['data'] = (is_array($decoded) && array_key_exists('data', $decoded)) ? $decoded['data'] : $decoded;
            $result['meta'] = (is_array($decoded) && isset($decoded['meta'])) ? $decoded['meta'] : null;

            return $result;
        }

        if (is_array($decoded) && isset($decoded['error']) && is_array($decoded['error'])) {
            $result['code']    = isset($decoded['error']['code']) ? (string) $decoded['error']['code'] : 'API_ERROR';
            $result['message'] = isset($decoded['error']['message']) ? (string) $decoded['error']['message'] : '';
        } else {
            $result['code']    = 'API_ERROR';
            $result['message'] = 'NoHoldPay returned HTTP ' . $status . '.';
        }

        return $result;
    }

    private static function logCall(array $gatewayParams, $action, $requestBody, $responseBody, $status, $curlError)
    {
        if (!function_exists('logModuleCall')) {
            return;
        }

        $secrets = array();
        $key     = self::apiKey($gatewayParams);
        if ($key !== '') {
            $secrets[] = $key;
        }
        if (!empty($gatewayParams['nhpWebhookSecret'])) {
            $secrets[] = (string) $gatewayParams['nhpWebhookSecret'];
        }

        logModuleCall(
            'noholdpay',
            $action,
            $requestBody === null ? '' : $requestBody,
            $responseBody === false ? ('curl: ' . $curlError) : $responseBody,
            array('http_status' => $status),
            $secrets
        );
    }

    /**
     * Truncate to a BYTE budget without splitting a multibyte character.
     *
     * A character cap is the wrong tool here: the API counts bytes, so a short
     * store name written in Japanese, Cyrillic or Greek is 2-3 bytes per
     * character and passes a character cap while still failing every checkout.
     *
     * mb_strcut is guarded because mbstring is a RECOMMENDED WHMCS extension, not
     * a required one.
     */
    public static function capBytes($value, $maxBytes)
    {
        $value    = (string) $value;
        $maxBytes = (int) $maxBytes;

        if (strlen($value) <= $maxBytes) {
            return $value;
        }

        if (function_exists('mb_strcut')) {
            return trim(mb_strcut($value, 0, $maxBytes, 'UTF-8'));
        }

        return self::capBytesWithoutMbstring($value, $maxBytes);
    }

    /**
     * The mbstring-free path, split out so the test suite can exercise it on every
     * run rather than only on a host that happens to lack the extension.
     */
    private static function capBytesWithoutMbstring($value, $maxBytes)
    {
        $cut = substr($value, 0, $maxBytes);

        // Only trim when the cut actually landed INSIDE a character. A complete
        // multibyte character ends on a continuation byte, so walking back
        // unconditionally would throw away a character that fitted perfectly.
        // The test is the first byte we dropped: if it is a continuation byte
        // (10xxxxxx) then a character straddles the boundary.
        if (isset($value[$maxBytes]) && (ord($value[$maxBytes]) & 0xC0) === 0x80) {
            while ($cut !== '' && (ord($cut[strlen($cut) - 1]) & 0xC0) === 0x80) {
                $cut = substr($cut, 0, -1);
            }
            if ($cut !== '' && (ord($cut[strlen($cut) - 1]) & 0xC0) === 0xC0) {
                $cut = substr($cut, 0, -1);
            }
        }

        return trim($cut);
    }
}
