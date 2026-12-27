<?php
/**
 * NoHoldPay - non-custodial crypto payments for WHMCS.
 *
 * Redirect-to-hosted-checkout. The buyer pays an address derived from the
 * merchant's own wallet, so funds never pass through the platform, and the
 * invoice is settled from a signed webhook that is independently re-verified
 * before anything is written.
 *
 * Three functions are deliberately ABSENT and must stay absent:
 *
 *   noholdpay_capture           Its presence is what makes WHMCS classify a module
 *                               as a merchant gateway at activation, enable
 *                               Attempt Capture, hand it to the daily
 *                               card-processing task, and mail customers a
 *                               payment-failed notice on every renewal. Crypto
 *                               cannot be auto-charged. The safety property is the
 *                               absence of the function, not the module category.
 *   noholdpay_refund            This is non-custodial. The platform cannot move
 *                               funds, so returning success would tell an admin
 *                               money was returned when nothing was sent.
 *   noholdpay_cancelSubscription  No subscription is ever created. If a merchant
 *                               migrates services from another gateway, the old
 *                               provider's agreement id survives on the service.
 *                               A stub returning success would make WHMCS forget
 *                               that id while the old provider kept billing.
 *
 * @link https://docs.noholdpay.com
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

define('NOHOLDPAY_VERSION', '1.0.1');
define('NOHOLDPAY_DIR', __DIR__ . '/noholdpay');

require_once NOHOLDPAY_DIR . '/lib/Money.php';
require_once NOHOLDPAY_DIR . '/lib/Url.php';
require_once NOHOLDPAY_DIR . '/lib/Api.php';
require_once NOHOLDPAY_DIR . '/lib/Webhook.php';
require_once NOHOLDPAY_DIR . '/lib/Events.php';
require_once NOHOLDPAY_DIR . '/lib/Verify.php';
require_once NOHOLDPAY_DIR . '/lib/Credit.php';
require_once NOHOLDPAY_DIR . '/lib/Schema.php';
require_once NOHOLDPAY_DIR . '/lib/Store.php';
require_once NOHOLDPAY_DIR . '/lib/Invoice.php';
require_once NOHOLDPAY_DIR . '/lib/Checkout.php';

function noholdpay_MetaData()
{
    return array(
        'DisplayName'                 => 'NoHoldPay - Crypto Payments',
        'APIVersion'                  => '1.1',
        'DisableLocalCreditCardInput' => true,
        'TokenisedStorage'            => false,
    );
}

function noholdpay_config()
{
    $callbackPath = '/modules/gateways/callback/noholdpay.php';

    return array(
        'FriendlyName' => array(
            'Type'  => 'System',
            'Value' => 'NoHoldPay - Crypto Payments',
        ),
        'nhpApiKey' => array(
            'FriendlyName' => 'API Key',
            'Type'         => 'password',
            'Size'         => '60',
            'Description'  => 'Your NoHoldPay API key. A pk_test_ key runs against testnets and a '
                . 'pk_live_ key against mainnet. The key prefix decides the mode, so there is no '
                . 'separate test switch.',
        ),
        'nhpWebhookSecret' => array(
            'FriendlyName' => 'Webhook Signing Secret',
            'Type'         => 'password',
            'Size'         => '60',
            'Description'  => 'Add the callback URL below as a webhook endpoint on your API key in '
                . 'the NoHoldPay dashboard, then paste the signing secret here. Payments are not '
                . 'credited until this is set.',
        ),
        'nhpWebhookPath' => array(
            'FriendlyName' => 'Callback URL',
            'Type'         => 'System',
            'Value'        => 'Your store address followed by ' . $callbackPath,
        ),
        'nhpApiUrl' => array(
            'FriendlyName' => 'API Base URL',
            'Type'         => 'text',
            'Size'         => '40',
            'Default'      => NoHoldPayApi::DEFAULT_BASE_URL,
            'Description'  => 'Leave this alone unless you run a self-hosted NoHoldPay instance.',
        ),
        'nhpWebhookTolerance' => array(
            'FriendlyName' => 'Webhook Time Tolerance',
            'Type'         => 'text',
            'Size'         => '8',
            'Default'      => (string) NoHoldPayWebhook::DEFAULT_TOLERANCE,
            'Description'  => 'Seconds a webhook timestamp may differ from this server clock before '
                . 'it is rejected. Default 300, maximum 900. A value under 60 is treated as unset and '
                . 'the 300 default is used. If webhooks are being rejected for a time difference, the '
                . 'real fix is to sync this server clock.',
        ),
        'nhpAcceptedTokens' => array(
            'FriendlyName' => 'Accepted Coins',
            'Type'         => 'text',
            'Size'         => '60',
            'Description'  => 'Optional. A comma separated list of CHAIN:SYMBOL pairs, for example '
                . 'ETH:USDC,BASE:USDC,BTC:BTC. Leave empty to offer every coin your API key allows.',
        ),
        'nhpRestrictToAccepted' => array(
            'FriendlyName' => 'Restrict To Accepted Coins',
            'Type'         => 'yesno',
            'Description'  => 'Tick to stop buyers paying with any coin outside the list above. '
                . 'Leave unticked and the list only decides which coin the checkout opens on.',
        ),
        'nhpMinInvoice' => array(
            'FriendlyName' => 'Minimum Invoice Amount',
            'Type'         => 'text',
            'Size'         => '10',
            'Default'      => '0',
            'Description'  => 'Optional. Below this amount the pay button is replaced with a notice '
                . 'asking the buyer to choose another method. Every chain has a minimum invoice '
                . 'value, so very small invoices cannot be paid in crypto.',
        ),
        'nhpDebug' => array(
            'FriendlyName' => 'Debug Logging',
            'Type'         => 'yesno',
            'Description'  => 'Record extra detail in the gateway log. Secrets are never written to '
                . 'the log whether this is on or off.',
        ),
    );
}

/**
 * The pay control rendered onto the invoice.
 *
 * Two properties of this output are load-bearing and easy to regress.
 *
 * It returns an ANCHOR, never a form. WHMCS's own guide suggests a POST form, but
 * the mass-payment template wraps its whole page in one form, and an HTML parser
 * silently discards a nested form - so a form-based button is simply dead there,
 * with nothing visible in code review to show it. An anchor works on every
 * surface. The cost is that on the post-checkout forwarding page the buyer lands
 * on the invoice and clicks once more, which is visible and recoverable.
 *
 * It creates NOTHING on a plain render. This function runs on every view of an
 * unpaid invoice, including refreshes, back-button navigations, emailed links and
 * an admin previewing a client's invoice. Creating a payment here would mint one
 * per view and start its expiry clock before the buyer had expressed any intent.
 * The first render returns a link back to this same invoice carrying a marker, and
 * only the marked render resolves a payment.
 */
function noholdpay_link($params)
{
    return NoHoldPayCheckout::render($params);
}
