# Laravel Payment Gateway

Take, verify and refund payments in Laravel through Bangladeshi payment gateways.

The package only talks to the gateways. You store the credentials (in the config or your database) and the payments wherever you like, and pass them in, so each client of your app can use a different gateway without code changes. The package has no tables, routes or views.

**The request and the response are the same for every gateway.** Only the gateway key and the credentials change.

| Gateway                 | Key          | Credentials                                                                        | Customer pays by | IPN | Refund |
| ----------------------- | ------------ | ---------------------------------------------------------------------------------- | ---------------- | --- | ------ |
| SSLCommerz              | `sslcommerz` | `store_id`, `store_password`                                                       | `url`            | yes | yes    |
| bKash                   | `bkash`      | `app_key`, `app_secret`, `username`, `password`                                    | `url`            | no  | yes    |
| BRAC Bank (CyberSource) | `brac`       | `merchant_id`, `profile_id`, `access_key`, `secret_key`, `key_id`, `shared_secret` | `html`           | yes | yes    |
| CityTouch               | `citytouch`  | `loginname`, `login_password`                                                      | `html`           | no  | no     |
| Gpay                    | `gpay`       | `app_id`, `app_key`, `merchant_id`, `counter_no`                                   | `url`            | yes | yes    |
| MTB QR                  | `mtbqr`      | `api_key`, `userid`, `password`, `mid`                                             | `qr`             | no  | no     |

## Requirements

PHP 8.2+ and Laravel 11, 12 or 13.

## Installation

```bash
composer require sudippalash/payment-gateway
```

The service provider and the `Payment` facade are registered automatically. The gateways' live URLs are used unless you set:

```dotenv
PAYMENT_GATEWAY_SANDBOX=true
```

To add your credentials, or to change the timeout or a gateway's URL, publish the config:

```bash
php artisan vendor:publish --tag=payment-gateway-config
```

Each gateway in the config has two lists:

```php
'sslcommerz' => [
    // ...
    'fields' => [           // the keys the gateway needs: "text" or "secret"
        'store_id' => 'text',
        'store_password' => 'secret',
    ],
    'credentials' => [      // your values for those keys
        'store_id' => 'your-store-id',
        'store_password' => 'your-store-password',
    ],
],
```

Pass the values to every call:

```php
$credentials = config("payment-gateway.gateways.{$gateway}.credentials");
```

The package never reads `credentials` itself. You can leave them empty and load the credentials from your database instead, so each client of your app can use its own gateway account.

## The six methods

```php
use Sudip\PaymentGateway\Facades\Payment;

Payment::pay($gateway, $credentials, $payment);              // start a payment
Payment::callback($gateway, $credentials, $payment, $data);  // the gateway sent the customer back
Payment::ipn($gateway, $credentials, $payment, $data);       // the gateway notified your server
Payment::verify($gateway, $credentials, $payment);           // ask the gateway for a payment's status
Payment::refund($gateway, $credentials, $refundData);        // refund a payment
Payment::verifyRefund($gateway, $credentials, $refundData);  // ask the gateway for a refund's status
```

## Request

Every method takes `$gateway` (a key from the table above) and `$credentials` (that gateway's credentials, e.g. `['store_id' => '...', 'store_password' => '...']`). The other parameters are listed below and are the same for every gateway.

Each method needs different keys. Pass only the keys listed for that method; "Required" says which gateways need a key.

### `pay($gateway, $credentials, $payment)`

| `$payment` key   | Required | Value                                                              |
| ---------------- | -------- | ------------------------------------------------------------------ |
| `transaction_id` | yes      | Your unique id for the payment. It is sent to the gateway.         |
| `amount`         | yes      | The amount to pay.                                                 |
| `currency`       | no       | Defaults to `BDT`.                                                 |
| `callback_url`   | yes      | Where the gateway sends the customer back.                         |
| `ipn_url`        | no       | Where the gateway notifies your server.                            |
| `created_at`     | no       | When the payment was made (a date string or Carbon). Defaults to today. |
| `name`, `email`, `phone`, `description` | no | The customer, and what the payment is for.        |

### `callback($gateway, $credentials, $payment, $data)` and `ipn(...)`

`$data` is the data the gateway sent, e.g. `$request->all()`.

| `$payment` key      | Required | Value                                                           |
| ------------------- | -------- | --------------------------------------------------------------- |
| `transaction_id`    | yes      | The same id you gave `pay()`.                                   |
| `pg_transaction_id` | bKash, MTB QR | The `pg_transaction_id` that `pay()` returned.             |
| `created_at`        | Gpay, for a payment made on an earlier day | When the payment was made. Gpay checks the status by `transaction_id` and this date. Defaults to today. |

### `verify($gateway, $credentials, $payment)`

| `$payment` key      | Required | Value                                                           |
| ------------------- | -------- | --------------------------------------------------------------- |
| `transaction_id`    | yes      | The same id you gave `pay()`.                                   |
| `pg_transaction_id` | bKash, BRAC Bank, CityTouch, MTB QR | The `pg_transaction_id` that `pay()` or `callback()` returned. These gateways can only look up a payment by their own id. |
| `created_at`        | Gpay, for a payment made on an earlier day | When the payment was made. Gpay finds the payment by `transaction_id` and this date. Defaults to today. |

### `refund($gateway, $credentials, $refundData)`

`$refundData` holds a few keys of the payment, plus the refund's own keys.

| `$refundData` key   | Required | Value                                                           |
| ------------------- | -------- | --------------------------------------------------------------- |
| `transaction_id`    | yes      | The same id you gave `pay()`.                                   |
| `pg_transaction_id` | all except Gpay | The `pg_transaction_id` that `pay()`, `callback()` or `verify()` returned. |
| `created_at`        | Gpay, for a payment made on an earlier day | When the payment was made. Gpay finds the payment by `transaction_id` and this date. Defaults to today. |
| `currency`          | no       | Defaults to `BDT`.                                              |
| `refund_id`         | yes      | Your unique id for the refund.                                  |
| `refund_amount`     | yes      | The amount to refund.                                           |
| `refund_reason`     | no       | Why the payment is refunded.                                    |

### `verifyRefund($gateway, $credentials, $refundData)`

`refund_pg_transaction_id` is the `pg_transaction_id` that `refund()` returned: store it with the refund.

| `$refundData` key          | Required | Value                                                    |
| -------------------------- | -------- | -------------------------------------------------------- |
| `pg_transaction_id`        | bKash    | The payment's `pg_transaction_id`. bKash finds the refund through the payment. |
| `refund_pg_transaction_id` | SSLCommerz, BRAC Bank | The `pg_transaction_id` that `refund()` returned. |
| `refund_id`                | Gpay     | The same `refund_id` you gave `refund()`.                |
| `refund_created_at`        | Gpay, for a refund made on an earlier day | When the refund was made. Defaults to today. |

## Response

Every method returns an array with the same keys for every gateway. A key the gateway has no value for is `null`.

**`pay()`**

| Key          | Value                                                                           |
| ------------ | ------------------------------------------------------------------------------- |
| `success`    | `true` when the payment was started.                                            |
| `message`    | The gateway's message, or why the payment wasn't started.                       |
| `url`        | Redirect the customer to this URL.                                              |
| `html`       | Or show this page: it sends the customer to the gateway.                        |
| `qr`         | Or show this text as a QR code, and call `verify()` until the payment is paid.  |
| `pg_transaction_id` | The gateway's id for the payment, if the gateway gives one at this point. Store it. |
| `response`   | The gateway's raw response as an array.                                         |

On success exactly one of `url`, `html` and `qr` is set. That is the only difference between the gateways, and one `match` handles all of them (see [Usage](#usage)).

**`callback()`, `ipn()` and `verify()`**

| Key          | Value                                                                           |
| ------------ | ------------------------------------------------------------------------------- |
| `success`    | `true` only when `status` is `paid`.                                            |
| `message`    | The gateway's message, or why the payment isn't paid.                           |
| `status`     | `paid`, `pending`, `failed` or `cancelled`.                                     |
| `pg_transaction_id` | The gateway's id for the payment. Store it: `verify()` and `refund()` need it. |
| `amount`     | The amount the gateway charged. Compare it with your own amount before you deliver. |
| `response`   | The gateway's raw response as an array.                                         |

| `status`    | Meaning                                                                          |
| ----------- | -------------------------------------------------------------------------------- |
| `paid`      | The gateway confirmed the payment.                                               |
| `pending`   | Not paid yet, or the gateway couldn't be reached. Call `verify()` again later.   |
| `failed`    | The gateway refused the payment.                                                 |
| `cancelled` | The customer cancelled the payment.                                              |

A payment the gateway confirms for a different `transaction_id` than yours is never `paid`. The package does not check the amount: compare the `amount` in the result with your own.

**`refund()` and `verifyRefund()`**

| Key          | Value                                                                           |
| ------------ | ------------------------------------------------------------------------------- |
| `success`    | `true` only when `status` is `refunded`.                                        |
| `message`    | The gateway's message, or why the payment wasn't refunded.                      |
| `status`     | `refunded`, `pending` (the gateway is still processing it) or `failed`.         |
| `pg_transaction_id` | The gateway's id for the refund. Store it: `verifyRefund()` needs it.    |
| `amount`     | The refunded amount.                                                            |
| `response`   | The gateway's raw response as an array.                                         |

`verifyRefund()` also returns `pending` when the gateway couldn't be reached: call it again later.

The status values are also available as constants: `PaymentStatus::PAID`, `PENDING`, `FAILED`, `CANCELLED` and `REFUNDED` (`Sudip\PaymentGateway\PaymentStatus`).

**Errors.** The methods don't throw when something goes wrong (a missing credential, a gateway that refuses the request or can't be reached): `success` is `false` and `message` explains why. The result never contains a `secret` credential, so it's safe to log. Only an unknown gateway key throws an `InvalidArgumentException`.

## Usage

For a complete, ready-to-copy routes file and controller, see the [examples](examples) folder. The snippets below show the main steps.

The routes below belong to your app. They must accept `GET` and `POST`:

```php
Route::any('payment/callback', [PaymentController::class, 'callback'])->name('payment.callback');
Route::any('payment/ipn', [PaymentController::class, 'ipn'])->name('payment.ipn');
```

The gateways post to them without your CSRF token, so skip CSRF for them in `bootstrap/app.php`:

```php
->withMiddleware(function (Middleware $middleware): void {
    $middleware->validateCsrfTokens(except: ['payment/callback', 'payment/ipn']);
})
```

Find your transaction from the data the gateway sends: `tran_id` (SSLCommerz), `req_transaction_uuid` (BRAC Bank), `merchanRefNo` (CityTouch) and `orderNo` (Gpay) hold your `transaction_id`. bKash sends only `paymentID`: the `pg_transaction_id` that `pay()` returned. MTB QR has no callback. See `findTransactionByGatewayData()` in the [example controller](examples/app/Http/Controllers/PaymentController.php).

In the snippets, `$transaction` is your saved payment (from your database, a JSON file, ...) and `$credentials` the gateway's credentials. Each call gets only the keys it needs.

### 1. Start a payment

```php
$payment = [
    'transaction_id' => $transaction['transaction_id'],
    'amount' => $transaction['amount'],
    'callback_url' => route('payment.callback'),
    'ipn_url' => route('payment.ipn'),
    'created_at' => $transaction['created_at'],
    'name' => $transaction['name'],
    'email' => $transaction['email'],
    'phone' => $transaction['phone'],
];

$result = Payment::pay($transaction['gateway'], $credentials, $payment);

if (! $result['success']) {
    return back()->withErrors($result['message']);
}

// Save $result['pg_transaction_id'] with the transaction.

return match (true) {
    isset($result['url']) => redirect()->away($result['url']),
    isset($result['html']) => response($result['html']),
    default => view('payment.qr', ['qr' => $result['qr']]),
};
```

### 2. Callback: the gateway sends the customer back

```php
$payment = [
    'transaction_id' => $transaction['transaction_id'],
    'pg_transaction_id' => $transaction['pg_transaction_id'], // bKash, MTB QR
    'created_at' => $transaction['created_at'], // Gpay
];

$result = Payment::callback($transaction['gateway'], $credentials, $payment, $request->all());

// Save $result['status'] and $result['pg_transaction_id'] with the transaction.
```

### 3. IPN: the gateway notifies your server

Pass `ipn_url` to `pay()`. The gateways that support it (SSLCommerz, BRAC Bank, Gpay) call it server to server, even when the customer never comes back. `ipn()` takes the same keys as `callback()`:

```php
$payment = [
    'transaction_id' => $transaction['transaction_id'],
    'pg_transaction_id' => $transaction['pg_transaction_id'],
    'created_at' => $transaction['created_at'],
];

$result = Payment::ipn($transaction['gateway'], $credentials, $payment, $request->all());

return response()->json(['status' => $result['status']]);
```

The callback and the IPN can both arrive, in any order. Once a transaction is `paid` (`PaymentStatus::PAID`), don't change it again, and compare `$result['amount']` with your own amount before you mark it paid.

### 4. Verify: check a payment's status

When a payment is still pending in your app (the callback never arrived, or the customer closed the browser), ask the gateway for its status, e.g. from a scheduled command or a "check status" button:

```php
$payment = [
    'transaction_id' => $transaction['transaction_id'], // SSLCommerz, Gpay
    'pg_transaction_id' => $transaction['pg_transaction_id'], // bKash, BRAC Bank, CityTouch, MTB QR
    'created_at' => $transaction['created_at'], // Gpay
];

$result = Payment::verify($transaction['gateway'], $credentials, $payment);
```

### 5. Refund

```php
$refundData = [
    'transaction_id' => $transaction['transaction_id'],
    'pg_transaction_id' => $transaction['pg_transaction_id'], // every gateway except Gpay
    'created_at' => $transaction['created_at'], // Gpay
    'refund_id' => 'RF-1001',
    'refund_amount' => 100,
    'refund_reason' => 'Out of stock',
];

$result = Payment::refund($transaction['gateway'], $credentials, $refundData);
```

The package doesn't keep track of earlier refunds: check the refundable amount yourself.

Store the `pg_transaction_id` from the result with the refund. When `refund()` returns `pending`, check the refund again later, e.g. from a scheduled command:

```php
$refundData = [
    'pg_transaction_id' => $transaction['pg_transaction_id'], // bKash
    'refund_id' => $refund['refund_id'], // Gpay
    'refund_pg_transaction_id' => $refund['pg_transaction_id'], // SSLCommerz, BRAC Bank
    'refund_created_at' => $refund['created_at'], // Gpay
];

$result = Payment::verifyRefund($transaction['gateway'], $credentials, $refundData);
```

## Gateway notes

How each gateway works behind the shared methods:

- **SSLCommerz**: `pg_transaction_id` is the `val_id`, available from `callback()` on. `verify()` looks the payment up by your `transaction_id`, so it works without a `pg_transaction_id`.
- **bKash**: `pg_transaction_id` is the `paymentID` returned by `pay()`. `callback()` executes the payment when the customer approved it. There is no `ipn_url`: the bKash webhook is set up in the bKash merchant panel. The access token is cached for 55 minutes.
- **BRAC Bank**: `pay()` makes no request; it returns a signed form. `callback()` and `ipn()` check CyberSource's signature. `verify()` needs the `pg_transaction_id` from `callback()`. A payment that isn't settled yet is voided, which always cancels the full amount; a settled payment is refunded. `verifyRefund()` looks the refund up by its own id. CyberSource can take a few minutes to know a new refund; until then the status is `pending`.
- **CityTouch**: whole amounts only. No IPN and no refund API. `verify()` needs the `pg_transaction_id` from `callback()`.
- **Gpay**: finds an order by your `transaction_id` and the date of `created_at` (defaults to today), so pass `created_at` for a payment made on another day. `callback()` and `ipn()` check the status the same way as `verify()`. Only one refund per payment. A refund is found by its `refund_id` and the day it was made, so pass `refund_created_at` to `verifyRefund()` for a refund made on another day.
- **MTB QR**: no payment page, no callback and no IPN. Show `qr` as a QR code and call `verify()` until the status is `paid`. No refund API.

## Building a settings form

`Payment::gateways()` returns every gateway with its name and the credential keys it needs (`fields`). Your `credentials` values are left out, so it's safe to show:

```php
foreach (Payment::gateways() as $key => $gateway) {
    $gateway['name'];   // "SSLCommerz"
    $gateway['fields']; // ['store_id' => 'text', 'store_password' => 'secret']
}
```

Store `secret` values encrypted (e.g. with an `encrypted:array` cast) and never send them back to the browser.

## Adding a gateway

1. Add a folder to `src/Drivers` with:
   - a driver class that extends `Sudip\PaymentGateway\Drivers\Driver` (which implements `PaymentInterface`) and has `pay()`, `callback()`, `ipn()`, `verify()`, `refund()` and `verifyRefund()`;
   - a trait for talking to the gateway (signing, tokens, requests).

   `Driver` has defaults for a gateway whose callback and IPN only need a status check, and for a gateway without refunds.
2. Add an entry to the `gateways` array in the config with its `name`, `driver` (your class), `url`, `sandbox_url`, `fields` and `credentials`.

In your own app, do both in the published config. To add the gateway to the package, send a pull request with a test.

## Testing

```bash
composer test
```

In your app, fake the gateway requests with `Http::fake()`.

## License

MIT. See [LICENSE](LICENSE).
