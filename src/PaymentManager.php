<?php

namespace Sudip\PaymentGateway;

use Closure;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Sudip\PaymentGateway\Contracts\PaymentInterface;
use Throwable;

/**
 * The request and the answer are the same for every gateway.
 *
 * Request: $credentials (the gateway's fields in the config) and $payment:
 * - transaction_id: the app's unique id for the payment, which the gateway is given (the "tran id").
 * - amount, currency (BDT when left out).
 * - created_at: when the payment was made, optional (today when left out).
 * - pg_transaction_id: the id pay() or callback() answered, once there is one.
 * - callback_url, ipn_url, name, email, phone, description: for pay().
 *
 * Answer: always the same keys (null when a gateway has nothing for one),
 * never a "secret" credential, so it is safe to log. Nothing throws but an
 * unknown gateway.
 */
class PaymentManager
{
    /**
     * Every gateway in config/payment-gateway.php, keyed by gateway, e.g. to build a settings form.
     *
     * @return array<string, array{name: string, driver: class-string<PaymentInterface>, url: string, sandbox_url: string, fields: array<string, 'text'|'secret'>}>
     */
    public function gateways(): array
    {
        return config('payment-gateway.gateways');
    }

    /**
     * The driver of a gateway, e.g. driver('bkash').
     */
    public function driver(string $gateway): PaymentInterface
    {
        $driver = config("payment-gateway.gateways.{$gateway}.driver");

        if (! $driver) {
            throw new InvalidArgumentException("Unsupported payment gateway: {$gateway}");
        }

        return app($driver);
    }

    /**
     * Start a payment.
     *
     * On success one of url (send the customer there), html (show this page;
     * it posts the customer to the gateway) or qr (show this text as a QR
     * code, then ask verify() until it is paid) is set. pg_transaction_id is the
     * gateway's id for the payment when it has one already: keep it.
     *
     * @return array{success: bool, message: string, url: ?string, html: ?string, qr: ?string, pg_transaction_id: ?string, response: ?array}
     *
     * @throws InvalidArgumentException for a gateway that isn't in the config.
     */
    public function pay(string $gateway, array $credentials, array $payment): array
    {
        $payment += ['currency' => 'BDT'];

        return $this->call(
            $gateway,
            $credentials,
            ['url' => null, 'html' => null, 'qr' => null, 'pg_transaction_id' => null],
            fn (PaymentInterface $driver) => $driver->pay($credentials, $payment)
        );
    }

    /**
     * The gateway sent the customer back to callback_url: $data is what it sent.
     *
     * @return array{success: bool, status: 'paid'|'pending'|'failed'|'cancelled', message: string, pg_transaction_id: ?string, amount: mixed, response: ?array}
     *
     * @throws InvalidArgumentException for a gateway that isn't in the config.
     */
    public function callback(string $gateway, array $credentials, array $payment, array $data): array
    {
        return $this->status($gateway, $credentials, $payment, fn (PaymentInterface $driver) => $driver->callback($credentials, $payment, $data));
    }

    /**
     * The gateway notified the server at ipn_url: $data is what it sent.
     *
     * @return array{success: bool, status: 'paid'|'pending'|'failed'|'cancelled', message: string, pg_transaction_id: ?string, amount: mixed, response: ?array}
     *
     * @throws InvalidArgumentException for a gateway that isn't in the config.
     */
    public function ipn(string $gateway, array $credentials, array $payment, array $data): array
    {
        return $this->status($gateway, $credentials, $payment, fn (PaymentInterface $driver) => $driver->ipn($credentials, $payment, $data));
    }

    /**
     * Ask the gateway for the status of a payment, e.g. to sync one whose callback never arrived.
     *
     * @return array{success: bool, status: 'paid'|'pending'|'failed'|'cancelled', message: string, pg_transaction_id: ?string, amount: mixed, response: ?array}
     *
     * @throws InvalidArgumentException for a gateway that isn't in the config.
     */
    public function verify(string $gateway, array $credentials, array $payment): array
    {
        return $this->status($gateway, $credentials, $payment, fn (PaymentInterface $driver) => $driver->verify($credentials, $payment));
    }

    /**
     * Give money back.
     *
     * status is refunded, pending (the gateway is still at it) or failed;
     * success is true only for refunded. pg_transaction_id is the gateway's id for the refund.
     *
     * @param  array{id?: string, amount: float|string, reason?: string}  $refund
     * @return array{success: bool, status: 'refunded'|'pending'|'failed', message: string, pg_transaction_id: ?string, amount: mixed, response: ?array}
     *
     * @throws InvalidArgumentException for a gateway that isn't in the config.
     */
    public function refund(string $gateway, array $credentials, array $payment, array $refund): array
    {
        $payment += ['currency' => 'BDT'];

        return $this->call($gateway, $credentials, ['status' => 'failed', 'pg_transaction_id' => null, 'amount' => null], function (PaymentInterface $driver) use ($credentials, $payment, $refund) {
            $result = $driver->refund($credentials, $payment, $refund);

            return ['success' => $result['status'] === 'refunded'] + $result;
        });
    }

    /**
     * The answer of callback(), ipn() and verify().
     *
     * status is paid, pending (not paid yet, or the gateway couldn't be asked:
     * ask again), failed or cancelled; success is true only for paid. A payment
     * the gateway answers for another id or another amount than $payment's is
     * not paid. pg_transaction_id is the id to keep for verify() and refund().
     */
    private function status(string $gateway, array $credentials, array $payment, Closure $ask): array
    {
        $defaults = ['status' => 'pending', 'pg_transaction_id' => $payment['pg_transaction_id'] ?? null, 'amount' => null];

        return $this->call($gateway, $credentials, $defaults, function (PaymentInterface $driver) use ($payment, $ask) {
            $result = $ask($driver);
            $id = $result['transaction_id'] ?? null;
            unset($result['transaction_id']);

            if ($result['status'] === 'paid' && isset($id, $payment['transaction_id']) && (string) $id !== (string) $payment['transaction_id']) {
                // Someone else's paid payment, sent to this one's callback.
                $result = ['status' => 'pending', 'message' => "The gateway answered for payment {$id}, not {$payment['transaction_id']}."] + $result;
            }

            if ($result['status'] === 'paid' && isset($result['amount'], $payment['amount']) && abs((float) $result['amount'] - (float) $payment['amount']) >= 0.01) {
                $result = ['status' => 'failed', 'message' => "The gateway took {$result['amount']}, not {$payment['amount']}."] + $result;
            }

            return ['success' => $result['status'] === 'paid'] + $result;
        });
    }

    /**
     * Run a driver call and give its answer the shape every answer has.
     */
    private function call(string $gateway, array $credentials, array $defaults, Closure $action): array
    {
        $driver = $this->driver($gateway);
        $gatewayName = config("payment-gateway.gateways.{$gateway}.name");
        $fields = config("payment-gateway.gateways.{$gateway}.fields", []);

        $result = null;

        foreach (array_keys($fields) as $field) {
            if (blank($credentials[$field] ?? null)) {
                $result = ['message' => "{$gatewayName} needs the {$field} credential."];
                break;
            }
        }

        try {
            $result ??= $action($driver);
        } catch (Throwable $e) {
            // A gateway that answers with an HTTP error still has an answer to show.
            $result = ['message' => $e->getMessage(), 'response' => $e instanceof RequestException ? $e->response->json() : null];
        }

        // The same keys for every gateway, whatever the driver gave.
        $shape = ['success' => false, 'message' => ''] + $defaults + ['response' => null];
        $result = array_merge($shape, array_intersect_key(array_filter($result, fn ($value) => $value !== null), $shape));

        $hideSecrets = fn (string $text) => $this->hideSecrets($text, $credentials, $fields);

        // An error can hold the request or a whole response page, so it is cut short.
        $result['message'] = Str::limit($hideSecrets((string) $result['message']), 300);

        if ($result['message'] === '') {
            $result['message'] = $result['success'] ? "{$gatewayName} accepted the request." : "{$gatewayName} did not accept the request.";
        }

        if (is_array($result['response'])) {
            array_walk_recursive($result['response'], function (&$value) use ($hideSecrets) {
                $value = is_string($value) ? $hideSecrets($value) : $value;
            });
        }

        return $result;
    }

    /**
     * The text with every "secret" credential replaced by ***.
     */
    private function hideSecrets(string $text, array $credentials, array $fields): string
    {
        foreach ($fields as $field => $type) {
            $secret = $credentials[$field] ?? null;

            if ($type !== 'secret' || ! is_scalar($secret) || (string) $secret === '') {
                continue;
            }

            $secret = (string) $secret;

            // A gateway can echo the secret as it is, JSON-escaped, URL-encoded or Base64 encoded.
            $text = str_replace(
                [$secret, trim(json_encode($secret), '"'), urlencode($secret), rawurlencode($secret), base64_encode($secret)],
                '***',
                $text
            );
        }

        return $text;
    }
}
