<?php

use Sudip\PaymentGateway\Drivers\Bkash\Bkash;
use Sudip\PaymentGateway\Drivers\Brac\Brac;
use Sudip\PaymentGateway\Drivers\CityTouch\CityTouch;
use Sudip\PaymentGateway\Drivers\Gpay\Gpay;
use Sudip\PaymentGateway\Drivers\MtbQr\MtbQr;
use Sudip\PaymentGateway\Drivers\SslCommerz\SslCommerz;

/*
|--------------------------------------------------------------------------
| Payment Gateways
|--------------------------------------------------------------------------
|
| Credentials are not stored here. The app passes them to every call
| (Payment::pay(), verify(), refund(), ...), so they can be stored anywhere:
| in the database, in .env, etc.
|
| Each gateway has:
| - name: the display name.
| - driver: the class that talks to the gateway (implements PaymentInterface).
| - url / sandbox_url: the gateway's live and test base URL.
| - credentials: the credential keys the gateway needs, each "text" or "secret". Use
|   them to build a settings form. Store secret values encrypted.
|
*/

return [
    // When true, every request goes to the gateways' test URLs (sandbox_url).
    'sandbox' => env('PAYMENT_GATEWAY_SANDBOX', false),

    // How many seconds to wait for a gateway's response.
    'timeout' => 30,

    'gateways' => [
        'sslcommerz' => [
            'name' => 'SSLCommerz',
            'driver' => SslCommerz::class,
            'url' => 'https://securepay.sslcommerz.com',
            'sandbox_url' => 'https://sandbox.sslcommerz.com',
            'credentials' => [
                'store_id' => 'text',
                'store_password' => 'secret',
            ],
        ],

        'bkash' => [
            'name' => 'bKash',
            'driver' => Bkash::class,
            'url' => 'https://tokenized.pay.bka.sh/v1.2.0-beta/tokenized/checkout',
            'sandbox_url' => 'https://tokenized.sandbox.bka.sh/v1.2.0-beta/tokenized/checkout',
            'credentials' => [
                'app_key' => 'text',
                'app_secret' => 'secret',
                'username' => 'text',
                'password' => 'secret',
            ],
        ],

        // BRAC Bank card payments through CyberSource: Secure Acceptance for paying,
        // the REST API (api_url) for checking and refunding payments.
        'brac' => [
            'name' => 'BRAC Bank',
            'driver' => Brac::class,
            'url' => 'https://secureacceptance.cybersource.com',
            'sandbox_url' => 'https://testsecureacceptance.cybersource.com',
            'api_url' => 'https://api.cybersource.com',
            'sandbox_api_url' => 'https://apitest.cybersource.com',
            'credentials' => [
                'merchant_id' => 'text',
                'profile_id' => 'text',
                'access_key' => 'text',
                'secret_key' => 'secret',
                'key_id' => 'text',
                'shared_secret' => 'secret',
            ],
        ],

        'citytouch' => [
            'name' => 'CityTouch',
            'driver' => CityTouch::class,
            'url' => 'https://citytouch.com.bd/merchant-gateway',
            'sandbox_url' => 'https://k2.citybankplc.com/merchant-gateway',
            'credentials' => [
                'loginname' => 'text',
                'login_password' => 'secret',
            ],
        ],

        'gpay' => [
            'name' => 'Gpay',
            'driver' => Gpay::class,
            'url' => 'https://pg.shamadhan.com.bd',
            'sandbox_url' => 'http://161.248.247.249:8084',
            'credentials' => [
                'app_id' => 'text',
                'app_key' => 'secret',
                'merchant_id' => 'text',
                'counter_no' => 'text',
            ],
        ],

        'mtbqr' => [
            'name' => 'MTB QR',
            'driver' => MtbQr::class,
            'url' => 'https://services.mutualtrustbank.com/merchantservice',
            'sandbox_url' => 'https://uat.mutualtrustbank.com/RetailFinance',
            'credentials' => [
                'api_key' => 'secret',
                'userid' => 'text',
                'password' => 'secret',
                'mid' => 'text',
            ],
        ],
    ],
];
