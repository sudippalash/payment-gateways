<?php

namespace Sudip\PaymentGateway\Drivers\Bkash;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use InvalidArgumentException;
use RuntimeException;

trait BkashTrait
{
    /**
     * The stored id comes first: the callback's could be another payment's.
     */
    protected function paymentId(array $payment, array $data = []): string
    {
        return $payment['pg_transaction_id'] ?? $data['paymentID']
            ?? throw new InvalidArgumentException('bKash needs the pg_transaction_id that pay() answered.');
    }

    protected function completed(?array $data): bool
    {
        return ($data['transactionStatus'] ?? null) === 'Completed' && filled($data['trxID'] ?? null);
    }

    protected function status(PendingRequest $http, string $paymentId): array
    {
        return $http->post($this->url('/payment/status'), ['paymentID' => $paymentId])->throw()->json() ?? [];
    }

    /**
     * The answer for what bKash said about a payment.
     */
    protected function answer(string $paymentId, array $data): array
    {
        return [
            'status' => $this->completed($data) ? 'paid' : 'pending',
            'message' => $data['statusMessage'] ?? null,
            'transaction_id' => $data['merchantInvoiceNumber'] ?? null,
            'pg_transaction_id' => $paymentId,
            'amount' => $data['amount'] ?? null,
            'response' => $data,
        ];
    }

    /**
     * A request with the token of these credentials. bKash tokens live an hour and grants are rate limited, so it is cached.
     */
    protected function authorised(array $credentials): PendingRequest
    {
        $key = 'payment-gateway.bkash.'.sha1($this->url().$credentials['app_key'].$credentials['username']);

        $token = Cache::remember($key, 3300, function () use ($credentials) {
            $response = $this->http()
                ->withHeaders(['username' => $credentials['username'], 'password' => $credentials['password']])
                ->post($this->url('/token/grant'), ['app_key' => $credentials['app_key'], 'app_secret' => $credentials['app_secret']])
                ->throw();

            return $response->json('id_token')
                ?? throw new RuntimeException('bKash gave no token: '.$response->json('statusMessage'));
        });

        return $this->http()->withHeaders(['Authorization' => $token, 'X-APP-Key' => $credentials['app_key']]);
    }
}
