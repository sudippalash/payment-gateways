<?php

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Sudip\PaymentGateway\Contracts\PaymentInterface;
use Sudip\PaymentGateway\Facades\Payment;

// Test credentials of each gateway.
const SSL = ['store_id' => 'store', 'store_password' => 'secret/pass'];
const BKASH = ['app_key' => 'key', 'app_secret' => 'app-secret', 'username' => 'user', 'password' => 'pass-word'];
const BRAC = ['merchant_id' => 'merchant', 'profile_id' => 'profile', 'access_key' => 'access', 'secret_key' => 'secret-key', 'key_id' => 'key-id', 'shared_secret' => 'c2hhcmVk'];
const CITY = ['loginname' => 'login', 'login_password' => 'pass-word'];
const GPAY = ['app_id' => 'app', 'app_key' => 'app-key', 'merchant_id' => 'merchant', 'counter_no' => '1'];
const MTB = ['api_key' => 'api-key', 'userid' => 'user', 'password' => 'pass-word', 'mid' => 'mid'];

const PAYMENT = ['transaction_id' => 'INV-1', 'amount' => 500, 'callback_url' => 'https://app.test/callback/INV-1'];

/**
 * Signs the fields the way CyberSource signs a Secure Acceptance callback: every field is signed.
 */
function bracSigned(array $fields, string $secretKey = 'secret-key'): array
{
    $fields['signed_field_names'] = implode(',', [...array_keys($fields), 'signed_field_names']);

    return $fields + ['signature' => bracSignature($fields, $secretKey)];
}

/**
 * HMAC-SHA256 of "name=value,..." over the fields listed in signed_field_names, Base64 encoded.
 */
function bracSignature(array $fields, string $secretKey): string
{
    $pairs = array_map(fn (string $name) => $name.'='.$fields[$name], explode(',', $fields['signed_field_names']));

    return base64_encode(hash_hmac('sha256', implode(',', $pairs), $secretKey, true));
}

/**
 * The hidden input fields of an HTML form, as name => value.
 */
function formFields(string $html): array
{
    preg_match_all('/name="([^"]+)" value="([^"]*)"/', $html, $matches);

    return array_map('html_entity_decode', array_combine($matches[1], $matches[2]));
}

test('every gateway has a driver, a name, fields and both addresses', function () {
    foreach (Payment::gateways() as $gateway => $settings) {
        expect(Payment::driver($gateway))->toBeInstanceOf(PaymentInterface::class)
            ->and($settings['name'])->toBeString()
            ->and($settings['fields'])->not->toBeEmpty()
            ->and($settings)->not->toHaveKey('credentials')
            ->and($settings['url'])->toStartWith('https://')
            ->and($settings['sandbox_url'])->toStartWith('http');
    }
});

test('an unknown gateway is refused', function () {
    Payment::pay('unknown', [], PAYMENT);
})->throws(InvalidArgumentException::class);

test('a missing credential is refused before anything is sent', function () {
    Http::fake();

    $result = Payment::pay('sslcommerz', ['store_id' => 'store'], PAYMENT);

    expect($result['success'])->toBeFalse()
        ->and($result['message'])->toContain('store_password')
        ->and($result['url'])->toBeNull();

    Http::assertNothingSent();
});

test('sandbox mode uses the sandbox address', function () {
    config(['payment-gateway.sandbox' => true]);
    Http::fake(['sandbox.sslcommerz.com/*' => Http::response(['GatewayPageURL' => 'https://sandbox.sslcommerz.com/pay/1'])]);

    expect(Payment::pay('sslcommerz', SSL, PAYMENT)['success'])->toBeTrue();
});

test('an HTTP error returns the gateway response with the credentials hidden', function () {
    Http::fake(['*' => Http::response(['failedreason' => 'password secret/pass is wrong'], 401)]);

    $result = Payment::pay('sslcommerz', SSL, PAYMENT);

    expect($result['success'])->toBeFalse()
        ->and($result['message'])->toContain('401')->not->toContain('secret/pass')->not->toContain('secret\/pass')
        ->and($result['response'])->toBe(['failedreason' => 'password *** is wrong']);
});

// SSLCommerz

test('an SSLCommerz payment is started', function () {
    Http::fake(['securepay.sslcommerz.com/gwprocess/*' => Http::response(['status' => 'SUCCESS', 'GatewayPageURL' => 'https://securepay.sslcommerz.com/pay/1'])]);

    $result = Payment::pay('sslcommerz', SSL, PAYMENT);

    expect($result)->toMatchArray(['success' => true, 'url' => 'https://securepay.sslcommerz.com/pay/1', 'html' => null, 'qr' => null, 'pg_transaction_id' => null]);

    Http::assertSent(fn (Request $request) => $request['store_id'] === 'store'
        && $request['store_passwd'] === 'secret/pass'
        && $request['tran_id'] === 'INV-1'
        && $request['total_amount'] === '500.00'
        && $request['currency'] === 'BDT'
        && $request['success_url'] === 'https://app.test/callback/INV-1');
});

test('an SSLCommerz payment the gateway refuses is not started', function () {
    Http::fake(['*' => Http::response(['status' => 'FAILED', 'failedreason' => 'Store Credential Error'])]);

    expect(Payment::pay('sslcommerz', SSL, PAYMENT))->toMatchArray(['success' => false, 'message' => 'Store Credential Error', 'url' => null]);
});

test('an SSLCommerz payment is verified with the val_id of the callback', function () {
    Http::fake(['*/validationserverAPI.php*' => Http::response(['status' => 'VALID', 'tran_id' => 'INV-1', 'val_id' => 'VAL1', 'amount' => '500.00', 'currency_amount' => '500.00'])]);

    $result = Payment::callback('sslcommerz', SSL, PAYMENT, ['status' => 'VALID', 'tran_id' => 'INV-1', 'val_id' => 'VAL1']);

    expect($result)->toMatchArray(['success' => true, 'status' => 'paid', 'pg_transaction_id' => 'VAL1', 'amount' => '500.00'])
        ->and($result)->not->toHaveKey('transaction_id');

    Http::assertSent(fn (Request $request) => $request['val_id'] === 'VAL1' && $request['store_passwd'] === 'secret/pass');
});

test('a payment the gateway confirms for another transaction_id is pending, not paid', function () {
    Http::fake(['*' => Http::response(['status' => 'VALID', 'val_id' => 'VAL1', 'tran_id' => 'INV-2', 'currency_amount' => '500.00'])]);

    $result = Payment::callback('sslcommerz', SSL, PAYMENT, ['status' => 'VALID', 'val_id' => 'VAL1']);

    expect($result)->toMatchArray(['success' => false, 'status' => 'pending']);
});

test('an SSLCommerz callback without a valid payment is failed, cancelled or pending', function (array $callback, string $status) {
    Http::fake(['*' => Http::response(['status' => 'INVALID_TRANSACTION'])]);

    expect(Payment::callback('sslcommerz', SSL, PAYMENT, $callback))->toMatchArray(['success' => false, 'status' => $status]);
})->with([
    [['status' => 'FAILED', 'tran_id' => 'INV-1'], 'failed'],
    [['status' => 'CANCELLED', 'tran_id' => 'INV-1'], 'cancelled'],
    [['status' => 'VALID', 'val_id' => 'made-up'], 'pending'],
]);

test('a gateway that cannot be reached leaves the payment pending', function () {
    Http::fake(['*' => Http::response('Down', 500)]);

    expect(Payment::ipn('sslcommerz', SSL, PAYMENT, ['val_id' => 'VAL1']))->toMatchArray(['success' => false, 'status' => 'pending']);
});

test('an SSLCommerz payment whose callback never arrived is verified by its transaction_id', function (array $attempts, string $status, ?string $valId) {
    Http::fake(['*/merchantTransIDvalidationAPI.php*' => Http::response(['APIConnect' => 'DONE', 'element' => $attempts])]);

    expect(Payment::verify('sslcommerz', SSL, PAYMENT))->toMatchArray(['success' => $status === 'paid', 'status' => $status, 'pg_transaction_id' => $valId]);

    Http::assertSent(fn (Request $request) => $request['tran_id'] === 'INV-1' && $request['store_passwd'] === 'secret/pass');
})->with([
    'paid on the second attempt' => [[['status' => 'FAILED', 'tran_id' => 'INV-1'], ['status' => 'VALID', 'tran_id' => 'INV-1', 'val_id' => 'VAL2', 'currency_amount' => '500.00']], 'paid', 'VAL2'],
    'failed' => [[['status' => 'FAILED', 'tran_id' => 'INV-1', 'error' => 'Declined']], 'failed', null],
    'never tried' => [[], 'pending', null],
]);

test('an SSLCommerz payment is refunded by its bank id', function () {
    Http::fake([
        '*/validationserverAPI.php*' => Http::response(['status' => 'VALID', 'bank_tran_id' => 'BANK1']),
        '*/merchantTransIDvalidationAPI.php*' => Http::response(['status' => 'success', 'refund_ref_id' => 'REF1']),
    ]);

    $result = Payment::refund('sslcommerz', SSL, ['pg_transaction_id' => 'VAL1', 'refund_id' => 'RF-1', 'refund_amount' => 100, 'refund_reason' => 'Cancelled'] + PAYMENT);

    expect($result)->toMatchArray(['success' => true, 'status' => 'refunded', 'pg_transaction_id' => 'REF1']);

    Http::assertSent(fn (Request $request) => str_contains($request->url(), 'merchantTransIDvalidationAPI')
        && $request['bank_tran_id'] === 'BANK1' && $request['refund_amount'] === '100.00' && $request['refund_remarks'] === 'Cancelled');
});

test('an SSLCommerz refund is verified by its refund_ref_id', function (string $answer, string $status) {
    Http::fake(['*/merchantTransIDvalidationAPI.php*' => Http::response(['status' => $answer, 'refund_ref_id' => 'REF1'])]);

    expect(Payment::verifyRefund('sslcommerz', SSL, ['refund_pg_transaction_id' => 'REF1']))
        ->toMatchArray(['success' => $status === 'refunded', 'status' => $status, 'pg_transaction_id' => 'REF1']);

    Http::assertSent(fn (Request $request) => $request['refund_ref_id'] === 'REF1' && $request['store_id'] === 'store');
})->with([['refunded', 'refunded'], ['processing', 'pending'], ['cancelled', 'failed']]);

// bKash

test('a bKash payment is started, and the token is requested only once', function () {
    Http::fake([
        '*/token/grant' => Http::response(['id_token' => 'TOKEN']),
        '*/create' => Http::response(['paymentID' => 'PAY1', 'bkashURL' => 'https://pay.bka.sh/1', 'statusMessage' => 'Successful']),
    ]);

    $result = Payment::pay('bkash', BKASH, PAYMENT);
    Payment::pay('bkash', BKASH, PAYMENT);

    expect($result)->toMatchArray(['success' => true, 'url' => 'https://pay.bka.sh/1', 'pg_transaction_id' => 'PAY1']);

    Http::assertSentCount(3);
    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/token/grant')
        && $request->header('username') === ['user'] && $request['app_secret'] === 'app-secret');
    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/create')
        && $request->header('Authorization') === ['TOKEN'] && $request->header('X-APP-Key') === ['key']
        && $request['amount'] === '500.00' && $request['merchantInvoiceNumber'] === 'INV-1');
});

test('a bKash payment the customer approved is executed', function () {
    Http::fake([
        '*/token/grant' => Http::response(['id_token' => 'TOKEN']),
        '*/execute' => Http::response(['paymentID' => 'PAY1', 'trxID' => 'TRX1', 'transactionStatus' => 'Completed', 'amount' => '500.00', 'merchantInvoiceNumber' => 'INV-1']),
    ]);

    $result = Payment::callback('bkash', BKASH, ['pg_transaction_id' => 'PAY1'] + PAYMENT, ['paymentID' => 'PAY1', 'status' => 'success']);

    expect($result)->toMatchArray(['success' => true, 'status' => 'paid', 'pg_transaction_id' => 'PAY1', 'amount' => '500.00']);
});

test('a bKash payment that was executed before is asked for its status', function () {
    Http::fake([
        '*/token/grant' => Http::response(['id_token' => 'TOKEN']),
        '*/execute' => Http::response(['statusCode' => '2062', 'statusMessage' => 'The payment has already been completed']),
        '*/payment/status' => Http::response(['trxID' => 'TRX1', 'transactionStatus' => 'Completed', 'amount' => '500.00', 'merchantInvoiceNumber' => 'INV-1']),
    ]);

    expect(Payment::callback('bkash', BKASH, ['pg_transaction_id' => 'PAY1'] + PAYMENT, ['status' => 'success'])['status'])->toBe('paid');
});

test('a bKash payment is verified by its status, without executing it', function () {
    Http::fake([
        '*/token/grant' => Http::response(['id_token' => 'TOKEN']),
        '*/payment/status' => Http::response(['trxID' => 'TRX1', 'transactionStatus' => 'Completed', 'amount' => '500.00', 'merchantInvoiceNumber' => 'INV-1']),
    ]);

    expect(Payment::verify('bkash', BKASH, ['pg_transaction_id' => 'PAY1'] + PAYMENT))->toMatchArray(['success' => true, 'status' => 'paid']);

    Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/execute'));
});

test('a bKash payment the customer cancelled is not executed', function () {
    Http::fake();

    expect(Payment::callback('bkash', BKASH, ['pg_transaction_id' => 'PAY1'] + PAYMENT, ['paymentID' => 'PAY1', 'status' => 'cancel']))
        ->toMatchArray(['success' => false, 'status' => 'cancelled']);

    Http::assertNothingSent();
});

test('a bKash payment is refunded by its trxID', function () {
    Http::fake([
        '*/token/grant' => Http::response(['id_token' => 'TOKEN']),
        '*/payment/status' => Http::response(['trxID' => 'TRX1', 'transactionStatus' => 'Completed']),
        '*/payment/refund' => Http::response(['refundTrxID' => 'REF1', 'transactionStatus' => 'Completed']),
    ]);

    $result = Payment::refund('bkash', BKASH, ['pg_transaction_id' => 'PAY1', 'refund_amount' => 100] + PAYMENT);

    expect($result)->toMatchArray(['success' => true, 'status' => 'refunded', 'pg_transaction_id' => 'REF1']);

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/payment/refund')
        && $request['paymentID'] === 'PAY1' && $request['trxID'] === 'TRX1' && $request['amount'] === '100.00');
});

test('a bKash refund is verified without an amount, so nothing is given back', function () {
    Http::fake([
        '*/token/grant' => Http::response(['id_token' => 'TOKEN']),
        '*/payment/status' => Http::response(['trxID' => 'TRX1', 'transactionStatus' => 'Completed']),
        '*/payment/refund' => Http::response(['originalTrxID' => 'TRX1', 'refundTrxID' => 'REF1', 'transactionStatus' => 'Completed', 'amount' => '100.00']),
    ]);

    expect(Payment::verifyRefund('bkash', BKASH, ['pg_transaction_id' => 'PAY1']))
        ->toMatchArray(['success' => true, 'status' => 'refunded', 'pg_transaction_id' => 'REF1', 'amount' => '100.00']);

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/payment/refund')
        && $request->data() === ['paymentID' => 'PAY1', 'trxID' => 'TRX1']);
});

// BRAC Bank

test('a BRAC Bank payment is a signed form', function () {
    Http::fake();

    $result = Payment::pay('brac', BRAC, PAYMENT);

    expect($result['success'])->toBeTrue()
        ->and($result['html'])->toContain('action="https://secureacceptance.cybersource.com/pay"')
        ->toContain('name="transaction_uuid" value="INV-1"')
        ->toContain('name="amount" value="500.00"')
        ->not->toContain('secret-key');

    // The signature must match the one CyberSource computes over the signed fields.
    $fields = formFields($result['html']);

    expect($fields['signature'])->toBe(bracSignature($fields, 'secret-key'))
        ->and($fields['signed_field_names'])->toContain('amount')->toContain('transaction_uuid')->toContain('unsigned_field_names');

    Http::assertNothingSent();
});

test('a signed BRAC Bank callback is verified', function () {
    $callback = bracSigned(['decision' => 'ACCEPT', 'reason_code' => '100', 'auth_response' => '00', 'req_transaction_uuid' => 'INV-1', 'transaction_id' => 'CYB1', 'auth_amount' => '500.00']);

    expect(Payment::callback('brac', BRAC, PAYMENT, $callback))->toMatchArray(['success' => true, 'status' => 'paid', 'pg_transaction_id' => 'CYB1']);

    $cancel = bracSigned(['decision' => 'CANCEL', 'req_transaction_uuid' => 'INV-1']);

    expect(Payment::callback('brac', BRAC, PAYMENT, $cancel))->toMatchArray(['success' => false, 'status' => 'cancelled']);
});

test('a forged BRAC Bank callback is not paid', function (Closure $forge) {
    $callback = $forge(bracSigned(['decision' => 'DECLINE', 'reason_code' => '203', 'auth_response' => '05', 'req_transaction_uuid' => 'INV-1', 'transaction_id' => 'CYB1', 'auth_amount' => '500.00']));

    expect(Payment::callback('brac', BRAC, PAYMENT, $callback)['success'])->toBeFalse();
})->with([
    'a changed field' => [fn (array $callback) => ['decision' => 'ACCEPT', 'reason_code' => '100', 'auth_response' => '00'] + $callback],
    'another key' => [fn () => bracSigned(['decision' => 'ACCEPT', 'reason_code' => '100', 'auth_response' => '00', 'req_transaction_uuid' => 'INV-1', 'auth_amount' => '500.00'], 'guessed-key')],
    // The payment form from pay() has a valid signature made with the same key.
    'the pay form with an unsigned decision' => [function () {
        $payForm = formFields(Payment::pay('brac', BRAC, PAYMENT)['html']);

        return $payForm + ['decision' => 'ACCEPT', 'reason_code' => '100', 'auth_response' => '00', 'req_transaction_uuid' => 'INV-1', 'auth_amount' => '500.00'];
    }],
]);

test('a BRAC Bank payment that is not settled is voided, a settled one refunded', function (string $status, string $path) {
    Http::fake([
        '*/tss/v2/transactions/CYB1' => Http::response(['applicationInformation' => ['status' => $status, 'reasonCode' => 100], 'orderInformation' => ['amountDetails' => ['totalAmount' => '500.00']]]),
        '*/pts/v2/payments/CYB1/*' => Http::response(['id' => 'REF1', 'status' => $path === 'voids' ? 'VOIDED' : 'PENDING'], 201),
    ]);

    $result = Payment::refund('brac', BRAC, ['pg_transaction_id' => 'CYB1', 'refund_amount' => 500] + PAYMENT);

    expect($result)->toMatchArray(['success' => true, 'status' => 'refunded', 'pg_transaction_id' => 'REF1']);

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), "/pts/v2/payments/CYB1/{$path}")
        && $request->header('digest') === ['SHA-256='.base64_encode(hash('sha256', $request->body(), true))]
        && str_contains($request->header('signature')[0], 'keyid="key-id"'));
})->with([['PENDING', 'voids'], ['TRANSMITTED', 'refunds']]);

test('a BRAC Bank payment that is not settled cannot be given back in part', function () {
    Http::fake(['*/tss/v2/transactions/CYB1' => Http::response(['applicationInformation' => ['status' => 'PENDING'], 'orderInformation' => ['amountDetails' => ['totalAmount' => '500.00']]])]);

    expect(Payment::refund('brac', BRAC, ['pg_transaction_id' => 'CYB1', 'refund_amount' => 100] + PAYMENT))->toMatchArray(['success' => false, 'status' => 'failed']);

    Http::assertSentCount(1);
});

test('a BRAC Bank refund is verified by its own transaction', function () {
    Http::fake(['*/tss/v2/transactions/REF1' => Http::response([
        'applicationInformation' => ['status' => 'PENDING', 'reasonCode' => 100],
        'orderInformation' => ['amountDetails' => ['totalAmount' => '100.00']],
    ])]);

    expect(Payment::verifyRefund('brac', BRAC, ['refund_pg_transaction_id' => 'REF1']))
        ->toMatchArray(['success' => true, 'status' => 'refunded', 'pg_transaction_id' => 'REF1', 'amount' => '100.00']);
});

test('a BRAC Bank refund CyberSource does not know yet is pending', function () {
    Http::fake(['*/tss/v2/transactions/REF1' => Http::response(['message' => 'Not found'], 404)]);

    expect(Payment::verifyRefund('brac', BRAC, ['refund_pg_transaction_id' => 'REF1']))
        ->toMatchArray(['success' => false, 'status' => 'pending', 'pg_transaction_id' => 'REF1']);
});

// CityTouch

test('a CityTouch payment is a form with a token', function () {
    Http::fake(['*/gettoken' => Http::response(['status' => '100', 'transactionId' => 'TOKEN"1'])]);

    $result = Payment::pay('citytouch', CITY, ['phone' => '01712345678'] + PAYMENT);

    expect($result['success'])->toBeTrue()
        ->and($result['html'])->toContain('action="https://citytouch.com.bd/merchant-gateway/CityBank/merchant/userlogin"')
        ->toContain('name="transactionId" value="TOKEN&quot;1"')
        ->toContain('name="merchanRefNo" value="INV-1"')
        ->toContain('name="txnamount" value="500"');
});

test('CityTouch refuses an amount with a fraction', function () {
    Http::fake();

    expect(Payment::pay('citytouch', CITY, ['amount' => 500.5] + PAYMENT))->toMatchArray(['success' => false, 'html' => null]);

    Http::assertNothingSent();
});

test('a CityTouch payment is verified, and has no refund', function () {
    Http::fake(['*/validatetrn' => Http::response(['txnStatus' => '1', 'transactionId' => 'CITY1', 'txnamount' => '500'])]);

    expect(Payment::callback('citytouch', CITY, PAYMENT, ['transactionId' => 'CITY1', 'merchanRefNo' => 'INV-1', 'txnStatus' => '1']))
        ->toMatchArray(['success' => true, 'status' => 'paid', 'pg_transaction_id' => 'CITY1']);

    Http::assertSent(fn (Request $request) => $request['citySecureToken'] === 'CITY1' && $request['login_password'] === 'pass-word');

    expect(Payment::refund('citytouch', CITY, ['pg_transaction_id' => 'CITY1', 'refund_amount' => 500] + PAYMENT))
        ->toMatchArray(['success' => false, 'status' => 'failed', 'message' => 'CityTouch has no refund API.'])
        ->and(Payment::verifyRefund('citytouch', CITY, ['refund_pg_transaction_id' => 'REF1']))
        ->toMatchArray(['success' => false, 'status' => 'failed', 'message' => 'CityTouch has no refund API.']);
});

// Gpay

test('a Gpay payment is started with a signed order', function () {
    Http::fake(['*/CreateOrder.djson' => Http::response(['rspCode' => '000000', 'pagReturnUrl' => 'https://pg.shamadhan.com.bd/pay/1', 'tradeNo' => 'TRADE1'])]);

    // 2026-12-14 19:00 UTC is already the 15th in Dhaka.
    $result = Payment::pay('gpay', GPAY, ['created_at' => '2026-12-14 19:00:00', 'ipn_url' => 'https://app.test/ipn'] + PAYMENT);

    expect($result)->toMatchArray(['success' => true, 'url' => 'https://pg.shamadhan.com.bd/pay/1', 'pg_transaction_id' => 'TRADE1']);

    Http::assertSent(function (Request $request) {
        $data = $request->data();
        $signature = $data['signature'];
        unset($data['signature']);
        ksort($data, SORT_STRING);
        $pairs = implode('&', array_map(fn ($key, $value) => "{$key}={$value}", array_keys($data), $data));

        return $signature === base64_encode(hash('sha256', "app-key&{$pairs}&app-key", true))
            && $data['orderNo'] === 'INV-1' && $data['orderDate'] === '20261215' && $data['orderAmt'] === '500.00'
            && $data['bnkNotifyUrl'] === 'https://app.test/ipn';
    });
});

test('a Gpay payment is verified by its status', function (array $answer, string $status) {
    Http::fake(['*/QryPaymentSts.djson' => Http::response($answer + ['orderNo' => 'INV-1', 'orderAmt' => '500.00', 'tradeNo' => 'TRADE1'])]);

    expect(Payment::verify('gpay', GPAY, ['created_at' => '2026-12-15'] + PAYMENT)['status'])->toBe($status);
})->with([
    [['rspCode' => '000000', 'payStatus' => 'S'], 'paid'],
    [['rspCode' => '000000', 'payStatus' => 'F'], 'failed'],
    [['rspCode' => '000000', 'payStatus' => 'C'], 'cancelled'],
    [['rspCode' => '000000', 'payStatus' => 'P'], 'pending'],
    [['rspCode' => '100001', 'payStatus' => 'S'], 'pending'],
]);

test('Gpay takes today in Dhaka when the payment has no created_at', function () {
    Http::fake();
    // 19:00 UTC is already the 16th in Dhaka.
    $this->travelTo('2026-12-15 19:00:00');

    Payment::verify('gpay', GPAY, PAYMENT);

    Http::assertSent(fn (Request $request) => $request['orderDate'] === '20261216');
});

test('a Gpay refund that is still processing is asked once more', function () {
    Http::fake([
        '*/RefundOrder.djson' => Http::response(['rspCode' => '000000', 'refundStatus' => 'P', 'tradeNo' => 'REF1']),
        '*/QryRefundSts.djson' => Http::response(['rspCode' => '000000', 'refundStatus' => 'S']),
    ]);

    $result = Payment::refund('gpay', GPAY, ['created_at' => '2026-12-15', 'refund_id' => 'RF-1', 'refund_amount' => 100] + PAYMENT);

    expect($result)->toMatchArray(['success' => true, 'status' => 'refunded', 'pg_transaction_id' => 'REF1']);

    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), 'RefundOrder.djson')
        && $request['originOrderNo'] === 'INV-1' && $request['refundOrderNo'] === 'RF-1' && $request['refundAmt'] === '100.00');
});

test('a Gpay refund is verified by its id and day', function (array $answer, string $status) {
    Http::fake(['*/QryRefundSts.djson' => Http::response($answer + ['tradeNo' => 'REF1', 'refundAmt' => '100.00'])]);

    expect(Payment::verifyRefund('gpay', GPAY, ['refund_id' => 'RF-1', 'refund_created_at' => '2026-12-15'])['status'])->toBe($status);

    Http::assertSent(fn (Request $request) => $request['refundOrderNo'] === 'RF-1' && $request['refundOrderDate'] === '20261215');
})->with([
    [['rspCode' => '000000', 'refundStatus' => 'S'], 'refunded'],
    [['rspCode' => '000000', 'refundStatus' => 'P'], 'pending'],
    [['rspCode' => '000000', 'refundStatus' => 'F'], 'failed'],
    [['rspCode' => '100001', 'refundStatus' => 'S'], 'pending'],
]);

// MTB QR

test('an MTB QR payment answers the text of the QR code', function () {
    Http::fake(['*/generateDynamicQr' => Http::response(['RespCode' => '000', 'Details' => ['tranId' => base64_encode('TRAN1'), 'qrPayload' => base64_encode('000201...')]])]);

    $result = Payment::pay('mtbqr', MTB, PAYMENT);

    expect($result)->toMatchArray(['success' => true, 'qr' => '000201...', 'pg_transaction_id' => 'TRAN1', 'url' => null]);

    Http::assertSent(fn (Request $request) => $request->header('MTB-API-Key') === [base64_encode('api-key')]
        && $request['userid'] === base64_encode('user') && $request['password'] === base64_encode('pass-word')
        && $request['checksum'] === sha1('mid=mid&invoiceRef=INV-1&amount=500.00'));
});

test('an MTB QR payment is pending until the QR is paid, and has no refund', function () {
    Http::fake(['*/dynamicQRStatus' => Http::sequence()
        ->push(['RespCode' => '999', 'RespDesc' => 'QR code not found', 'Details' => ['qrStatus' => 'In Progress']])
        ->push(['RespCode' => '000', 'Details' => ['qrStatus' => 'Accepted', 'amount' => '500.00']])]);

    $payment = ['pg_transaction_id' => 'TRAN1'] + PAYMENT;

    expect(Payment::verify('mtbqr', MTB, $payment))->toMatchArray(['success' => false, 'status' => 'pending', 'pg_transaction_id' => 'TRAN1'])
        ->and(Payment::verify('mtbqr', MTB, $payment))->toMatchArray(['success' => true, 'status' => 'paid', 'pg_transaction_id' => 'TRAN1'])
        ->and(Payment::refund('mtbqr', MTB, ['refund_amount' => 500] + $payment)['success'])->toBeFalse();

    Http::assertSent(fn (Request $request) => $request['checksum'] === sha1('tranId=TRAN1&userid='.base64_encode('user')));
});

// The same request and result for every gateway

test('every gateway returns the same keys for every call', function () {
    // The gateways return nothing useful here, but the result keys must still all be there.
    Http::fake(['*' => Http::response([])]);

    $payment = ['pg_transaction_id' => 'GW1', 'created_at' => '2026-12-15', 'ipn_url' => 'https://app.test/ipn/INV-1', 'phone' => '01712345678'] + PAYMENT;
    $status = ['success', 'message', 'status', 'pg_transaction_id', 'amount', 'response'];

    foreach (['sslcommerz' => SSL, 'bkash' => BKASH, 'brac' => BRAC, 'citytouch' => CITY, 'gpay' => GPAY, 'mtbqr' => MTB] as $gateway => $credentials) {
        expect(array_keys(Payment::pay($gateway, $credentials, $payment)))->toBe(['success', 'message', 'url', 'html', 'qr', 'pg_transaction_id', 'response'])
            ->and(array_keys(Payment::callback($gateway, $credentials, $payment, ['any' => 'thing'])))->toBe($status)
            ->and(array_keys(Payment::ipn($gateway, $credentials, $payment, ['any' => 'thing'])))->toBe($status)
            ->and(array_keys(Payment::verify($gateway, $credentials, $payment)))->toBe($status)
            ->and(array_keys(Payment::refund($gateway, $credentials, ['refund_id' => 'RF-1', 'refund_amount' => 100] + $payment)))->toBe($status)
            ->and(array_keys(Payment::verifyRefund($gateway, $credentials, ['refund_id' => 'RF-1', 'refund_pg_transaction_id' => 'REF1', 'refund_created_at' => '2026-12-15'] + $payment)))->toBe($status);
    }
});

test('the ipn_url is sent to the gateways that accept one', function () {
    Http::fake(['*' => Http::response(['GatewayPageURL' => 'https://securepay.sslcommerz.com/pay/1'])]);

    $payment = ['ipn_url' => 'https://app.test/ipn/INV-1'] + PAYMENT;

    // SSLCommerz: a request field.
    Payment::pay('sslcommerz', SSL, $payment);

    Http::assertSent(fn (Request $request) => $request['ipn_url'] === 'https://app.test/ipn/INV-1');

    // BRAC Bank: a signed field of the payment form, only when an ipn_url is given.
    $fields = formFields(Payment::pay('brac', BRAC, $payment)['html']);
    $fieldsWithoutIpn = formFields(Payment::pay('brac', BRAC, PAYMENT)['html']);

    expect($fields['override_backoffice_post_url'])->toBe('https://app.test/ipn/INV-1')
        ->and($fields['signed_field_names'])->toContain('override_backoffice_post_url')
        ->and($fieldsWithoutIpn)->not->toHaveKey('override_backoffice_post_url');
});
