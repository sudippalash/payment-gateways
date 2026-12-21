# Laravel Payment Gateway

Take, verify and refund payments in Laravel through Bangladeshi payment gateways.

The package only talks to the gateways. You store the credentials and the payments wherever you like (database, `.env`, ...) and pass them in, so each client of your app can use a different gateway without code changes. The package has no tables, routes or views.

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

To change the timeout or a gateway's URL, publish the config:

```bash
php artisan vendor:publish --tag=payment-gateway-config
```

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

You can build one `$payment` array with all the keys and pass it to every method: each method ignores the keys it doesn't use.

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
| `pg_transaction_id` | no       | The `pg_transaction_id` that `pay()` returned, if any.          |

### `verify($gateway, $credentials, $payment)`

| `$payment` key      | Required | Value                                                           |
| ------------------- | -------- | --------------------------------------------------------------- |
| `transaction_id`    | yes      | The same id you gave `pay()`.                                   |
| `pg_transaction_id` | bKash, BRAC Bank, CityTouch, MTB QR | The `pg_transaction_id` that `pay()` or `callback()` returned. These gateways can only look up a payment by their own id. |
| `created_at`        | Gpay, for a payment made on an earlier day | When the payment was made. Gpay finds an order by `transaction_id` and this date. Defaults to today. |

### `refund($gateway, $credentials, $refundData)`

`$refundData` is your `$payment` array plus the refund keys, e.g. `$payment + ['refund_id' => 'RF-1', 'refund_amount' => 100]`.

| `$refundData` key   | Required | Value                                                           |
| ------------------- | -------- | --------------------------------------------------------------- |
| `transaction_id`    | yes      | The same id you gave `pay()`.                                   |
| `pg_transaction_id` | all except Gpay | The `pg_transaction_id` that `pay()`, `callback()` or `verify()` returned. |
| `created_at`        | Gpay, for a payment made on an earlier day | When the payment was made. Gpay finds an order by `transaction_id` and this date. Defaults to today. |
| `currency`          | no       | Defaults to `BDT`.                                              |
| `refund_id`         | yes      | Your unique id for the refund.                                  |
| `refund_amount`     | yes      | The amount to refund.                                           |
| `refund_reason`     | no       | Why the payment is refunded.                                    |

### `verifyRefund($gateway, $credentials, $refundData)`

Pass the same `$refundData` you gave `refund()`, plus the `pg_transaction_id` that `refund()` returned, as `refund_pg_transaction_id`.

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

The routes below belong to your app. They must accept `GET` and `POST` and be excluded from CSRF verification. Put your own id in the URL: every gateway identifies the payment differently when it comes back, but your route already knows which payment it is.

```php
Route::any('payment/callback/{order}', [PaymentController::class, 'callback'])->name('payment.callback');
Route::any('payment/ipn/{order}', [PaymentController::class, 'ipn'])->name('payment.ipn');
```

Build the same `$payment` array for every call:

```php
private function payment(Order $order): array
{
    return [
        'transaction_id' => $order->number,
        'amount' => $order->amount,
        'created_at' => $order->created_at,
        'pg_transaction_id' => $order->pg_transaction_id,
        'callback_url' => route('payment.callback', $order),
        'ipn_url' => route('payment.ipn', $order),
        'name' => $order->name,
        'email' => $order->email,
        'phone' => $order->phone,
    ];
}
```

### 1. Start a payment

```php
$result = Payment::pay($order->gateway, $credentials, $this->payment($order));

if (! $result['success']) {
    return back()->withErrors($result['message']);
}

$order->update(['pg_transaction_id' => $result['pg_transaction_id']]);

return match (true) {
    isset($result['url']) => redirect()->away($result['url']),
    isset($result['html']) => response($result['html']),
    default => view('payment.qr', ['text' => $result['qr']]),
};
```

### 2. Callback: the gateway sends the customer back

```php
public function callback(Request $request, Order $order)
{
    $result = Payment::callback($order->gateway, $credentials, $this->payment($order), $request->all());

    $this->savePaymentResult($order, $result);

    return redirect()->route('orders.show', $order);
}
```

### 3. IPN: the gateway notifies your server

Pass `ipn_url` to `pay()`. The gateways that support it (SSLCommerz, BRAC Bank, Gpay) call it server to server, even when the customer never comes back.

```php
public function ipn(Request $request, Order $order)
{
    $result = Payment::ipn($order->gateway, $credentials, $this->payment($order), $request->all());

    $this->savePaymentResult($order, $result);

    return response()->json(['status' => $result['status']]);
}
```

The callback and the IPN can both arrive, in any order, so make sure a paid order is only handled once:

```php
use Sudip\PaymentGateway\PaymentStatus;

private function savePaymentResult(Order $order, array $result): void
{
    if ($order->status === PaymentStatus::PAID) {
        return;
    }

    $order->update([
        'status' => $result['status'],
        'pg_transaction_id' => $result['pg_transaction_id'] ?? $order->pg_transaction_id,
    ]);
}
```

### 4. Verify: check a payment's status

When a payment is still pending in your app (the callback never arrived, or the customer closed the browser), ask the gateway for its status, e.g. from a scheduled command or a "check status" button:

```php
$result = Payment::verify($order->gateway, $credentials, $this->payment($order));

$this->savePaymentResult($order, $result);
```

### 5. Refund

```php
$result = Payment::refund($order->gateway, $credentials, $this->payment($order) + [
    'refund_id' => $refund->number,
    'refund_amount' => 100,
    'refund_reason' => 'Order cancelled',
]);
```

The package doesn't keep track of earlier refunds: check the refundable amount yourself.

Store the `pg_transaction_id` from the result with the refund. When `refund()` returns `pending`, check the refund again later, e.g. from a scheduled command:

```php
$result = Payment::verifyRefund($order->gateway, $credentials, $this->payment($order) + [
    'refund_id' => $refund->number,
    'refund_pg_transaction_id' => $refund->pg_transaction_id,
    'refund_created_at' => $refund->created_at,
]);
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

`Payment::gateways()` returns every gateway with its name and credential fields:

```php
foreach (Payment::gateways() as $key => $gateway) {
    $gateway['name'];   // "SSLCommerz"
    $gateway['fields']; // ['store_id' => 'text', 'store_password' => 'secret']
}
```

Store `secret` fields encrypted (e.g. with an `encrypted:array` cast) and never send them back to the browser.

## Adding a gateway

1. Add a folder to `src/Drivers` with:
   - a driver class that extends `Sudip\PaymentGateway\Drivers\Driver` (which implements `PaymentInterface`) and has `pay()`, `callback()`, `ipn()`, `verify()`, `refund()` and `verifyRefund()`;
   - a trait for talking to the gateway (signing, tokens, requests).

   `Driver` has defaults for a gateway whose callback and IPN only need a status check, and for a gateway without refunds.
2. Add an entry to the `gateways` array in the config with its `name`, `driver` (your class), `url`, `sandbox_url` and `fields`.

In your own app, do both in the published config. To add the gateway to the package, send a pull request with a test.

## Testing

```bash
composer test
```

In your app, fake the gateway requests with `Http::fake()`.

## License

MIT. See [LICENSE](LICENSE).
