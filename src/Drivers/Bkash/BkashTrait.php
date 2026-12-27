<?php

namespace Sudip\PaymentGateway\Drivers\Bkash;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use RuntimeException;
use Sudip\PaymentGateway\PaymentStatus;

trait BkashTrait
{
    /**
     * bKash tokens are valid for one hour and token requests are rate limited,
     * so a token is cached for 55 minutes.
     */
    private const TOKEN_CACHE_SECONDS = 55 * 60;

    /**
     * The bKash paymentID of the payment. The stored id comes first, because
     * the id in the callback data could belong to another payment.
     *
     * @throws InvalidArgumentException when there is no paymentID.
     */
    protected function getPaymentId(array $payment, array $callbackData = []): string
    {
        $paymentId = $payment['pg_transaction_id'] ?? $callbackData['paymentID'] ?? null;

        if (blank($paymentId)) {
            throw new InvalidArgumentException('bKash needs the pg_transaction_id that pay() answered.');
        }

        return $paymentId;
    }

    protected function isCompleted(?array $response): bool
    {
        return ($response['transactionStatus'] ?? null) === 'Completed'
            && filled($response['trxID'] ?? null);
    }

    protected function fetchPaymentStatus(PendingRequest $request, string $paymentId): array
    {
        return $request->post($this->url('/payment/status'), ['paymentID' => $paymentId])->throw()->json() ?? [];
    }

    /**
     * The result of callback() and verify() for a bKash payment response.
     */
    protected function paymentResult(string $paymentId, array $response): array
    {
        return [
            'status' => $this->isCompleted($response) ? PaymentStatus::PAID : PaymentStatus::PENDING,
            'message' => $response['statusMessage'] ?? null,
            'transaction_id' => $response['merchantInvoiceNumber'] ?? null,
            'pg_transaction_id' => $paymentId,
            'amount' => $response['amount'] ?? null,
            'response' => $response,
        ];
    }

    /**
     * The result of refund() and verifyRefund() for a bKash refund response.
     */
    protected function refundResult(array $response, mixed $requestedAmount = null): array
    {
        $refunded = ($response['transactionStatus'] ?? null) === 'Completed'
            && filled($response['refundTrxID'] ?? null);

        return [
            'status' => $refunded ? PaymentStatus::REFUNDED : PaymentStatus::FAILED,
            'message' => $response['statusMessage'] ?? $response['errorMessage'] ?? null,
            'pg_transaction_id' => $response['refundTrxID'] ?? null,
            'amount' => $response['amount'] ?? $requestedAmount,
            'response' => $response,
        ];
    }

    /**
     * A request with a bKash token for these credentials.
     */
    protected function authorizedRequest(array $credentials): PendingRequest
    {
        $cacheKey = 'payment-gateway.bkash.'.sha1($this->url().$credentials['app_key'].$credentials['username']);

        $token = Cache::remember($cacheKey, self::TOKEN_CACHE_SECONDS, function () use ($credentials) {
            return $this->requestToken($credentials);
        });

        return $this->http()->withHeaders([
            'Authorization' => $token,
            'X-APP-Key' => $credentials['app_key'],
        ]);
    }

    /**
     * @throws RuntimeException when bKash gives no token.
     */
    protected function requestToken(array $credentials): string
    {
        $response = $this->http()
            ->withHeaders(['username' => $credentials['username'], 'password' => $credentials['password']])
            ->post($this->url('/token/grant'), [
                'app_key' => $credentials['app_key'],
                'app_secret' => $credentials['app_secret'],
            ])
            ->throw();

        $token = $response->json('id_token');

        if (blank($token)) {
            throw new RuntimeException('bKash gave no token: '.$response->json('statusMessage'));
        }

        return $token;
    }
}
