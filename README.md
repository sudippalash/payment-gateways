# Laravel Payment Gateway

Take, verify and refund payments from Laravel through Bangladeshi gateways. The package only talks to the gateways: you keep the credentials and the payments wherever you like (database, `.env`, ...) and pass them in, so each client can use a different gateway without code changes. It has no tables, routes or views.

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

The service provider and the `Payment` facade are registered automatically. The gateways' live addresses are used unless you set:

```dotenv
PAYMENT_GATEWAY_SANDBOX=true
```

To change the timeout or a gateway's address, publish the config:

```bash
php artisan vendor:publish --tag=payment-gateway-config
```

## The six calls

```php
use Sudip\PaymentGateway\Facades\Payment;

Payment::pay($gateway, $credentials, $payment);              // start a payment
Payment::callback($gateway, $credentials, $payment, $data);  // the gateway sent the customer back
Payment::ipn($gateway, $credentials, $payment, $data);       // the gateway notified your server
Payment::verify($gateway, $credentials, $payment);           // ask the gateway for the status (sync)
Payment::refund($gateway, $credentials, $refundData);        // give money back
Payment::verifyRefund($gateway, $credentials, $refundData);  // ask the gateway for a refund's status
```

## Request

Every call takes `$gateway` (the key from the table above) and `$credentials` (the gateway's credentials from the table above, e.g. `['store_id' => '...', 'store_password' => '...']`). The rest is listed per call below, and is the same for every gateway.

You can build one `$payment` array with all the keys and pass it to every call: a call ignores the keys it doesn't use.

### `pay($gateway, $credentials, $payment)`

| `$payment` key   | Required | Value                                                              |
| ---------------- | -------- | ------------------------------------------------------------------ |
| `transaction_id` | yes      | Your unique id for the payment, which the gateway is given.        |
| `amount`         | yes      | The amount.                                                        |
| `currency`       | no       | `BDT` when left out.                                               |
| `callback_url`   | yes      | Where the gateway sends the customer back.                         |
| `ipn_url`        | no       | Where the gateway notifies your server.                            |
| `created_at`     | no       | When the payment was made (a date string or Carbon). Today when left out. |
| `name`, `email`, `phone`, `description` | no | The customer and what is paid for.                |

### `callback($gateway, $credentials, $payment, $data)` and `ipn(...)`

`$data` is what the gateway sent, i.e. `$request->all()`.

| `$payment` key      | Required | Value                                                           |
| ------------------- | -------- | --------------------------------------------------------------- |
| `transaction_id`    | yes      | The same id `pay()` was given.                                  |
| `pg_transaction_id` | no       | The `pg_transaction_id` that `pay()` answered, if there was one. |

### `verify($gateway, $credentials, $payment)`

| `$payment` key      | Required | Value                                                           |
| ------------------- | -------- | --------------------------------------------------------------- |
| `transaction_id`    | yes      | The same id `pay()` was given.                                  |
| `pg_transaction_id` | bKash, BRAC Bank, CityTouch, MTB QR | The `pg_transaction_id` that `pay()` or `callback()` answered. These gateways can only be asked by their own id. |
| `created_at`        | Gpay, for a payment of an earlier day | When the payment was made. Gpay finds an order by `transaction_id` and this date; today is taken when left out. |

### `refund($gateway, $credentials, $refundData)`

`$refundData` is your `$payment` array plus the refund's own keys, e.g. `$payment + ['refund_id' => 'RF-1', 'refund_amount' => 100]`.

| `$refundData` key   | Required | Value                                                           |
| ------------------- | -------- | --------------------------------------------------------------- |
| `transaction_id`    | yes      | The same id `pay()` was given.                                  |
| `pg_transaction_id` | all but Gpay | The `pg_transaction_id` that `pay()`, `callback()` or `verify()` answered. |
| `created_at`        | Gpay, for a payment of an earlier day | When the payment was made. Gpay finds an order by `transaction_id` and this date; today is taken when left out. |
| `currency`          | no       | `BDT` when left out.                                            |
| `refund_id`         | yes      | Your unique id for the refund.                                  |
| `refund_amount`     | yes      | The amount to give back.                                        |
| `refund_reason`     | no       | Why it is given back.                                           |

### `verifyRefund($gateway, $credentials, $refundData)`

You can pass the same `$refundData` you gave `refund()`, plus the `pg_transaction_id` that `refund()` answered as `refund_pg_transaction_id`.

| `$refundData` key          | Required | Value                                                    |
| -------------------------- | -------- | -------------------------------------------------------- |
| `pg_transaction_id`        | bKash    | The payment's `pg_transaction_id`. bKash finds the refund by the payment. |
| `refund_pg_transaction_id` | SSLCommerz, BRAC Bank | The `pg_transaction_id` that `refund()` answered. |
| `refund_id`                | Gpay     | The same `refund_id` that `refund()` was given.          |
| `refund_created_at`        | Gpay, for a refund of an earlier day | When the refund was made. Today when left out. |

## Response

Every call answers an array with the same keys for every gateway. A key a gateway has nothing for is `null`.

**`pay()`**

| Key          | Value                                                                           |
| ------------ | ------------------------------------------------------------------------------- |
| `success`    | `true` when the payment was started.                                            |
| `message`    | The gateway's message, or why it wasn't started.                                |
| `url`        | Redirect the customer there.                                                    |
| `html`       | Or show this page: it posts the customer to the gateway.                        |
| `qr`         | Or draw this text as a QR code, and ask `verify()` until it is paid.            |
| `pg_transaction_id` | The gateway's id for the payment, when it has one already. Store it.            |
| `response`   | The gateway's own answer as an array.                                           |

Exactly one of `url`, `html` and `qr` is set on success; that is how the gateways differ, and one `match` handles all of them (see below).

**`callback()`, `ipn()` and `verify()`**

| Key          | Value                                                                           |
| ------------ | ------------------------------------------------------------------------------- |
| `success`    | `true` only when `status` is `paid`.                                            |
| `message`    | The gateway's message, or why it isn't paid.                                    |
| `status`     | `paid`, `pending`, `failed` or `cancelled`.                                     |
| `pg_transaction_id` | The gateway's id for the payment. Store it: `verify()` and `refund()` need it.  |
| `amount`     | The amount the gateway took. Compare it with your own amount before you deliver. |
| `response`   | The gateway's own answer as an array.                                           |

| `status`    | Meaning                                                                          |
| ----------- | -------------------------------------------------------------------------------- |
| `paid`      | The gateway confirms the payment.                                                |
| `pending`   | Not paid yet, or the gateway couldn't be asked. Ask again with `verify()`.       |
| `failed`    | The gateway refused it.                                                          |
| `cancelled` | The customer cancelled.                                                          |

A payment the gateway confirms for another `transaction_id` than yours is never `paid`. The package does not check the amount: compare the answer's `amount` with your own.

**`refund()` and `verifyRefund()`**

| Key          | Value                                                                           |
| ------------ | ------------------------------------------------------------------------------- |
| `success`    | `true` only when `status` is `refunded`.                                        |
| `message`    | The gateway's message, or why it wasn't refunded.                               |
| `status`     | `refunded`, `pending` (the gateway is still at it) or `failed`.                 |
| `pg_transaction_id` | The gateway's id for the refund. Store it: `verifyRefund()` needs it.          |
| `amount`     | The amount given back.                                                          |
| `response`   | The gateway's own answer as an array.                                           |

`verifyRefund()` also answers `pending` when the gateway couldn't be asked: ask again later.

Nothing throws when a call isn't done (a missing credential, a gateway that refuses or can't be reached): `success` is `false` and `message` says why. The answer never holds a `secret` credential, so it's safe to log. Only an unknown gateway key throws, an `InvalidArgumentException`.

## Usage

The routes below are yours; they must accept `GET` and `POST` and be excluded from CSRF verification. Put your own id in their path: every gateway names the payment differently when it comes back, and your route already knows which one it is.

```php
Route::any('payment/callback/{order}', [PaymentController::class, 'callback'])->name('payment.callback');
Route::any('payment/ipn/{order}', [PaymentController::class, 'ipn'])->name('payment.ipn');
```

The same `$payment` for every call:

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
        'name' => $order->name, 'email' => $order->email, 'phone' => $order->phone,
    ];
}
```

### 1. Pay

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

    $this->save($order, $result);

    return redirect()->route('orders.show', $order);
}
```

### 3. IPN: the gateway notifies your server

Pass `ipn_url` to `pay()`; the gateways that take one (SSLCommerz, BRAC Bank, Gpay) call it server to server, also when the customer never comes back.

```php
public function ipn(Request $request, Order $order)
{
    $result = Payment::ipn($order->gateway, $credentials, $this->payment($order), $request->all());

    $this->save($order, $result);

    return response()->json(['status' => $result['status']]);
}
```

The callback and the IPN can both arrive, in any order, so don't act on `paid` twice:

```php
private function save(Order $order, array $result): void
{
    if ($order->status !== 'paid') {
        $order->update(['status' => $result['status'], 'pg_transaction_id' => $result['pg_transaction_id'] ?? $order->pg_transaction_id]);
    }
}
```

### 4. Verify: sync a payment

When a payment is still pending on your side (the callback never arrived, the customer closed the browser), ask the gateway for its status by your `transaction_id`, e.g. from a scheduled command or a "check status" button:

```php
$result = Payment::verify($order->gateway, $credentials, $this->payment($order));

$this->save($order, $result);
```

### 5. Refund

```php
$result = Payment::refund($order->gateway, $credentials, $this->payment($order) + [
    'refund_id' => $refund->number,
    'refund_amount' => 100,
    'refund_reason' => 'Order cancelled',
]);
```

The package doesn't know what you refunded before: check that yourself.

Store the answer's `pg_transaction_id` with the refund. When `refund()` answers `pending`, ask again later, e.g. from a scheduled command:

```php
$result = Payment::verifyRefund($order->gateway, $credentials, $this->payment($order) + [
    'refund_id' => $refund->number,
    'refund_pg_transaction_id' => $refund->pg_transaction_id,
    'refund_created_at' => $refund->created_at,
]);
```

## Gateway notes

What each gateway does behind the same calls:

- **SSLCommerz**: `pg_transaction_id` is the `val_id`, known from `callback()` on. `verify()` asks by your `transaction_id`, so it works without a `pg_transaction_id`.
- **bKash**: `pg_transaction_id` is the `paymentID` from `pay()`. `callback()` executes the payment when the customer approved it. No `ipn_url`: its webhook is set up with bKash. The token is kept in your cache for 55 minutes.
- **BRAC Bank**: `pay()` makes no call, it signs a form. `callback()` and `ipn()` check CyberSource's signature. `verify()` needs the `pg_transaction_id` from `callback()`. A payment that isn't settled yet is voided, which is all or nothing; a settled one is refunded. `verifyRefund()` asks for the refund by its own id; CyberSource can take a few minutes to know a new one, and until then it answers `pending`.
- **CityTouch**: whole amounts only. No IPN, no refund API. `verify()` needs the `pg_transaction_id` from `callback()`.
- **Gpay**: knows an order by your `transaction_id` and the date of `created_at` (today when left out), so pass it for a payment of another day. `callback()` and `ipn()` ask the status like `verify()`. One refund per payment. A refund is known by its `refund_id` and the day it was made, so pass `refund_created_at` to `verifyRefund()` for a refund of another day.
- **MTB QR**: no hosted page, no callback, no IPN. Draw `qr` as a QR code and poll `verify()` until it is `paid`. No refund API.

## Building a settings form

`Payment::gateways()` returns every gateway with its name and fields:

```php
foreach (Payment::gateways() as $key => $gateway) {
    $gateway['name'];   // "SSLCommerz"
    $gateway['fields']; // ['store_id' => 'text', 'store_password' => 'secret']
}
```

A `secret` field should be stored encrypted (e.g. an `encrypted:array` cast) and never sent back to the browser.

## Adding a gateway

1. Add a folder to `src/Drivers` with a driver class that extends `Sudip\PaymentGateway\Drivers\Driver` (it implements `PaymentInterface`) and holds `pay()`, `callback()`, `ipn()`, `verify()`, `refund()` and `verifyRefund()`, and a trait for how the gateway is spoken to (signing, tokens, calls). `Driver` has defaults for a gateway whose callback and IPN are just a status check, and for one without refunds.
2. Add an entry to the `gateways` array in the config with its `name`, `driver` (your class), `url`, `sandbox_url` and `fields`.

In your own app, do both in the published config. To add it to the package, send a pull request with a test.

## Testing

```bash
composer test
```

In your app, fake the HTTP calls with `Http::fake()`.

## License

MIT. See [LICENSE](LICENSE).
