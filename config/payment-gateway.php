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
| Each gateway has:
| - name: the display name.
| - driver: the class that talks to the gateway (implements PaymentInterface).
| - url / sandbox_url: the gateway's live and test base URL.
| - fields: the credential keys the gateway needs, each "text" or "secret".
|   Use them to build a settings form.
| - credentials: your values for those keys. Fill them in the published
|   config and pass them to every call (Payment::pay(), verify(), refund(), ...):
|   config("payment-gateway.gateways.{$gateway}.credentials").
|
| The package never reads "credentials" itself: you can also leave them empty
| and pass credentials from anywhere else, e.g. your database (encrypted),
| so each client of your app can use its own gateway account.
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
            'fields' => [
                'store_id' => 'text',
                'store_password' => 'secret',
            ],
            'credentials' => [
                'store_id' => '',
                'store_password' => '',
            ],
        ],

        'bkash' => [
            'name' => 'bKash',
            'driver' => Bkash::class,
            'url' => 'https://tokenized.pay.bka.sh/v1.2.0-beta/tokenized/checkout',
            'sandbox_url' => 'https://tokenized.sandbox.bka.sh/v1.2.0-beta/tokenized/checkout',
            'fields' => [
                'app_key' => 'text',
                'app_secret' => 'secret',
                'username' => 'text',
                'password' => 'secret',
            ],
            'credentials' => [
                'app_key' => '',
                'app_secret' => '',
                'username' => '',
                'password' => '',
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
            'fields' => [
                'merchant_id' => 'text',
                'profile_id' => 'text',
                'access_key' => 'text',
                'secret_key' => 'secret',
                'key_id' => 'text',
                'shared_secret' => 'secret',
            ],
            'credentials' => [
                'merchant_id' => '',
                'profile_id' => '',
                'access_key' => '',
                'secret_key' => '',
                'key_id' => '',
                'shared_secret' => '',
            ],
        ],

        'citytouch' => [
            'name' => 'CityTouch',
            'driver' => CityTouch::class,
            'url' => 'https://citytouch.com.bd/merchant-gateway',
            'sandbox_url' => 'https://k2.citybankplc.com/merchant-gateway',
            'fields' => [
                'loginname' => 'text',
                'login_password' => 'secret',
            ],
            'credentials' => [
                'loginname' => '',
                'login_password' => '',
            ],
        ],

        'gpay' => [
            'name' => 'Gpay',
            'driver' => Gpay::class,
            'url' => 'https://pg.shamadhan.com.bd',
            'sandbox_url' => 'http://161.248.247.249:8084',
            'fields' => [
                'app_id' => 'text',
                'app_key' => 'secret',
                'merchant_id' => 'text',
                'counter_no' => 'text',
            ],
            'credentials' => [
                'app_id' => '',
                'app_key' => '',
                'merchant_id' => '',
                'counter_no' => '',
            ],
        ],

        'mtbqr' => [
            'name' => 'MTB QR',
            'driver' => MtbQr::class,
            'url' => 'https://services.mutualtrustbank.com/merchantservice',
            'sandbox_url' => 'https://uat.mutualtrustbank.com/RetailFinance',
            'fields' => [
                'api_key' => 'secret',
                'userid' => 'text',
                'password' => 'secret',
                'mid' => 'text',
            ],
            'credentials' => [
                'api_key' => '',
                'userid' => '',
                'password' => '',
                'mid' => '',
            ],
        ],
    ],
];
