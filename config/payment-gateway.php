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
| The credentials are not kept here: the app passes them to every call
| (Payment::pay(), verify(), refund(), ...), so they can live wherever the
| app keeps them (database, .env, ...).
|
| driver: the class that talks to the gateway (implements PaymentInterface).
| url / sandbox_url: the gateway's live and test address.
| fields: the credentials the gateway needs, "text" or "secret". An app can
| use them to build its settings form; secrets should be stored encrypted.
|
*/

return [
    // true sends everything to the gateways' test addresses (sandbox_url).
    'sandbox' => env('PAYMENT_GATEWAY_SANDBOX', false),

    // Seconds to wait for a gateway to answer.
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
        ],

        // BRAC Bank cards, through CyberSource: Secure Acceptance to pay, the REST API to check and refund.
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
                // Not a secret: it is part of the form the customer's browser posts.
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
            'fields' => [
                'loginname' => 'text',
                'login_password' => 'secret',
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
        ],
    ],
];
