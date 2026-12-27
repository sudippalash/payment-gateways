<?php

namespace Sudip\PaymentGateway;

use Closure;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Sudip\PaymentGateway\Contracts\PaymentInterface;
use Throwable;

/**
 * The entry point of the package, used through the Payment facade.
 *
 * Every method takes the gateway key (e.g. "bkash") and the gateway's
 * credentials, calls the gateway's driver and returns an array with the same
 * keys for every gateway. A key the gateway has no value for is null.
 *
 * The methods never throw, except for an unknown gateway key. When something
 * goes wrong (a missing credential, an HTTP error, missing data) the result has
 * success = false and a message that explains why. Secret credentials are
 * removed from the result, so it is safe to log.
 *
 * See PaymentInterface for the keys of $payment and $refundData.
 */
class PaymentManager
{
    /** Error messages longer than this are shortened: they can contain a whole HTTP response. */
    private const MAX_MESSAGE_LENGTH = 300;

    /**
     * Every gateway in config/payment-gateway.php, keyed by gateway key. Useful to build a settings form.
     *
     * The "credentials" values are left out, so the result is safe to show.
     *
     * @return array<string, array{name: string, driver: class-string<PaymentInterface>, url: string, sandbox_url: string, fields: array<string, 'text'|'secret'>}>
     */
    public function gateways(): array
    {
        return array_map(
            fn (array $gateway) => Arr::except($gateway, 'credentials'),
            config('payment-gateway.gateways'),
        );
    }

    /**
     * The driver of a gateway, e.g. driver('bkash').
     *
     * @throws InvalidArgumentException for a gateway that isn't in the config.
     */
    public function driver(string $gateway): PaymentInterface
    {
        $driverClass = $this->gatewayConfig($gateway, 'driver');

        if (! $driverClass) {
            throw new InvalidArgumentException("Unsupported payment gateway: {$gateway}");
        }

        return app($driverClass);
    }

    /**
     * Start a payment.
     *
     * On success exactly one of these is set:
     * - url: redirect the customer there.
     * - html: show this page; it sends the customer to the gateway.
     * - qr: show this text as a QR code, then call verify() until the payment is paid.
     *
     * pg_transaction_id is the gateway's id for the payment, if the gateway gives one at this point. Store it.
     *
     * @return array{success: bool, message: string, url: ?string, html: ?string, qr: ?string, pg_transaction_id: ?string, response: ?array}
     *
     * @throws InvalidArgumentException for a gateway that isn't in the config.
     */
    public function pay(string $gateway, array $credentials, array $payment): array
    {
        $payment['currency'] ??= 'BDT';

        $defaults = ['url' => null, 'html' => null, 'qr' => null, 'pg_transaction_id' => null];

        return $this->execute($gateway, $credentials, $defaults, function (PaymentInterface $driver) use ($credentials, $payment) {
            return $driver->pay($credentials, $payment);
        });
    }

    /**
     * Handle the customer coming back to callback_url. $data is what the gateway sent, e.g. $request->all().
     *
     * @return array{success: bool, status: 'paid'|'pending'|'failed'|'cancelled', message: string, pg_transaction_id: ?string, amount: mixed, response: ?array}
     *
     * @throws InvalidArgumentException for a gateway that isn't in the config.
     */
    public function callback(string $gateway, array $credentials, array $payment, array $data): array
    {
        return $this->paymentStatus($gateway, $credentials, $payment, function (PaymentInterface $driver) use ($credentials, $payment, $data) {
            return $driver->callback($credentials, $payment, $data);
        });
    }

    /**
     * Handle a notification the gateway sent to ipn_url. $data is what the gateway sent, e.g. $request->all().
     *
     * @return array{success: bool, status: 'paid'|'pending'|'failed'|'cancelled', message: string, pg_transaction_id: ?string, amount: mixed, response: ?array}
     *
     * @throws InvalidArgumentException for a gateway that isn't in the config.
     */
    public function ipn(string $gateway, array $credentials, array $payment, array $data): array
    {
        return $this->paymentStatus($gateway, $credentials, $payment, function (PaymentInterface $driver) use ($credentials, $payment, $data) {
            return $driver->ipn($credentials, $payment, $data);
        });
    }

    /**
     * Ask the gateway for the status of a payment, e.g. when its callback never arrived.
     *
     * @return array{success: bool, status: 'paid'|'pending'|'failed'|'cancelled', message: string, pg_transaction_id: ?string, amount: mixed, response: ?array}
     *
     * @throws InvalidArgumentException for a gateway that isn't in the config.
     */
    public function verify(string $gateway, array $credentials, array $payment): array
    {
        return $this->paymentStatus($gateway, $credentials, $payment, function (PaymentInterface $driver) use ($credentials, $payment) {
            return $driver->verify($credentials, $payment);
        });
    }

    /**
     * Refund a payment, fully or partly.
     *
     * $refundData: transaction_id, pg_transaction_id, created_at and currency of the payment,
     * plus refund_id, refund_amount and refund_reason.
     * pg_transaction_id in the result is the gateway's id for the refund: store it for verifyRefund().
     *
     * @param  array{transaction_id: string, pg_transaction_id?: string, currency?: string, created_at?: mixed, refund_id?: string, refund_amount: float|string, refund_reason?: string}  $refundData
     * @return array{success: bool, status: 'refunded'|'pending'|'failed', message: string, pg_transaction_id: ?string, amount: mixed, response: ?array}
     *
     * @throws InvalidArgumentException for a gateway that isn't in the config.
     */
    public function refund(string $gateway, array $credentials, array $refundData): array
    {
        $refundData['currency'] ??= 'BDT';

        $defaults = ['status' => PaymentStatus::FAILED, 'pg_transaction_id' => null, 'amount' => null];

        return $this->refundStatus($gateway, $credentials, $defaults, function (PaymentInterface $driver) use ($credentials, $refundData) {
            return $driver->refund($credentials, $refundData);
        });
    }

    /**
     * Ask the gateway for the status of a refund, e.g. one that refund() returned as pending.
     *
     * The status is pending when the gateway could not be asked: ask again later.
     *
     * @param  array{pg_transaction_id?: string, refund_id?: string, refund_pg_transaction_id?: string, refund_created_at?: mixed}  $refundData
     * @return array{success: bool, status: 'refunded'|'pending'|'failed', message: string, pg_transaction_id: ?string, amount: mixed, response: ?array}
     *
     * @throws InvalidArgumentException for a gateway that isn't in the config.
     */
    public function verifyRefund(string $gateway, array $credentials, array $refundData): array
    {
        $defaults = [
            'status' => PaymentStatus::PENDING,
            'pg_transaction_id' => $refundData['refund_pg_transaction_id'] ?? null,
            'amount' => null,
        ];

        return $this->refundStatus($gateway, $credentials, $defaults, function (PaymentInterface $driver) use ($credentials, $refundData) {
            return $driver->verifyRefund($credentials, $refundData);
        });
    }

    /**
     * Shared by callback(), ipn() and verify().
     *
     * success is true only when the status is paid. When the gateway can't be
     * asked, the status is pending, so the app can ask again later.
     */
    private function paymentStatus(string $gateway, array $credentials, array $payment, Closure $action): array
    {
        $defaults = [
            'status' => PaymentStatus::PENDING,
            'pg_transaction_id' => $payment['pg_transaction_id'] ?? null,
            'amount' => null,
        ];

        return $this->execute($gateway, $credentials, $defaults, function (PaymentInterface $driver) use ($payment, $action) {
            $result = $this->rejectOtherPayment($action($driver), $payment);
            $result['success'] = $result['status'] === PaymentStatus::PAID;

            return $result;
        });
    }

    /**
     * Shared by refund() and verifyRefund(). success is true only when the status is refunded.
     */
    private function refundStatus(string $gateway, array $credentials, array $defaults, Closure $action): array
    {
        return $this->execute($gateway, $credentials, $defaults, function (PaymentInterface $driver) use ($action) {
            $result = $action($driver);
            $result['success'] = $result['status'] === PaymentStatus::REFUNDED;

            return $result;
        });
    }

    /**
     * A driver may report a paid payment with another transaction_id than ours,
     * e.g. when the callback of one payment is sent to the callback URL of
     * another. Such a result can't be trusted, so it becomes pending.
     */
    private function rejectOtherPayment(array $result, array $payment): array
    {
        $reportedId = $result['transaction_id'] ?? null;
        $expectedId = $payment['transaction_id'] ?? null;

        if ($result['status'] !== PaymentStatus::PAID || $reportedId === null || $expectedId === null) {
            return $result;
        }

        if ((string) $reportedId === (string) $expectedId) {
            return $result;
        }

        $result['status'] = PaymentStatus::PENDING;
        $result['message'] = "The gateway answered for payment {$reportedId}, not {$expectedId}.";

        return $result;
    }

    /**
     * Run a driver call and return its result in the shape every result has.
     *
     * @param  array  $defaults  The result keys of this call, in order, with their default values.
     */
    private function execute(string $gateway, array $credentials, array $defaults, Closure $action): array
    {
        $driver = $this->driver($gateway);
        $result = $this->callDriver($gateway, $credentials, $driver, $action);

        return $this->formatResult($gateway, $credentials, $result, $defaults);
    }

    /**
     * Check the credentials, then run the driver call. An exception becomes a result with its message.
     */
    private function callDriver(string $gateway, array $credentials, PaymentInterface $driver, Closure $action): array
    {
        $missingField = $this->findMissingCredential($gateway, $credentials);

        if ($missingField !== null) {
            return ['message' => $this->gatewayName($gateway)." needs the {$missingField} credential."];
        }

        try {
            return $action($driver);
        } catch (Throwable $exception) {
            // An HTTP error response still carries the gateway's answer, which helps to find the problem.
            $response = $exception instanceof RequestException ? $exception->response->json() : null;

            return ['message' => $exception->getMessage(), 'response' => $response];
        }
    }

    /**
     * Give the result the same keys for every gateway, fill in a message and remove secret credentials.
     */
    private function formatResult(string $gateway, array $credentials, array $result, array $defaults): array
    {
        $template = ['success' => false, 'message' => ''] + $defaults + ['response' => null];

        $formatted = [];
        foreach ($template as $key => $default) {
            $formatted[$key] = $result[$key] ?? $default;
        }

        $secrets = $this->secretValues($gateway, $credentials);

        $message = $this->hideSecrets((string) $formatted['message'], $secrets);
        $formatted['message'] = Str::limit($message, self::MAX_MESSAGE_LENGTH);

        if ($formatted['message'] === '') {
            $formatted['message'] = $formatted['success']
                ? $this->gatewayName($gateway).' accepted the request.'
                : $this->gatewayName($gateway).' did not accept the request.';
        }

        if (is_array($formatted['response'])) {
            array_walk_recursive($formatted['response'], function (&$value) use ($secrets) {
                if (is_string($value)) {
                    $value = $this->hideSecrets($value, $secrets);
                }
            });
        }

        return $formatted;
    }

    /**
     * The first credential field of the gateway that is empty, or null when all are filled in.
     */
    private function findMissingCredential(string $gateway, array $credentials): ?string
    {
        foreach (array_keys($this->gatewayConfig($gateway, 'fields', [])) as $field) {
            if (blank($credentials[$field] ?? null)) {
                return $field;
            }
        }

        return null;
    }

    /**
     * The values of the credentials marked as "secret" in the config.
     *
     * @return string[]
     */
    private function secretValues(string $gateway, array $credentials): array
    {
        $secrets = [];

        foreach ($this->gatewayConfig($gateway, 'fields', []) as $field => $type) {
            $value = $credentials[$field] ?? null;

            if ($type === 'secret' && is_scalar($value) && (string) $value !== '') {
                $secrets[] = (string) $value;
            }
        }

        return $secrets;
    }

    /**
     * Replace every secret in the text with ***.
     *
     * @param  string[]  $secrets
     */
    private function hideSecrets(string $text, array $secrets): string
    {
        foreach ($secrets as $secret) {
            // A gateway may echo a secret as it is, JSON escaped, URL encoded or Base64 encoded.
            $variants = [
                $secret,
                trim(json_encode($secret), '"'),
                urlencode($secret),
                rawurlencode($secret),
                base64_encode($secret),
            ];

            $text = str_replace($variants, '***', $text);
        }

        return $text;
    }

    private function gatewayName(string $gateway): string
    {
        return $this->gatewayConfig($gateway, 'name', $gateway);
    }

    private function gatewayConfig(string $gateway, string $key, mixed $default = null): mixed
    {
        return config("payment-gateway.gateways.{$gateway}.{$key}", $default);
    }
}
