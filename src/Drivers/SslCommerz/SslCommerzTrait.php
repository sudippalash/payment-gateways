<?php

namespace Sudip\PaymentGateway\Drivers\SslCommerz;

use Sudip\PaymentGateway\PaymentStatus;

trait SslCommerzTrait
{
    /**
     * Ask SSLCommerz what it knows about a val_id.
     */
    protected function validateTransaction(array $credentials, string $valId): array
    {
        return $this->http()->get($this->url('/validator/api/validationserverAPI.php'), [
            'val_id' => $valId,
            'store_id' => $credentials['store_id'],
            'store_passwd' => $credentials['store_password'],
            'format' => 'json',
            'v' => 1,
        ])->throw()->json() ?? [];
    }

    protected function isValidTransaction(array $transaction): bool
    {
        return in_array($transaction['status'] ?? null, ['VALID', 'VALIDATED'], true);
    }

    /**
     * The result of callback() and verify() for an SSLCommerz transaction.
     *
     * @param  ?string  $fallbackStatus  The SSLCommerz status to use when the transaction isn't a valid payment.
     */
    protected function paymentResult(array $transaction, ?string $fallbackStatus, ?string $message): array
    {
        if ($this->isValidTransaction($transaction)) {
            return [
                'status' => PaymentStatus::PAID,
                'message' => null,
                'transaction_id' => $transaction['tran_id'] ?? null,
                'pg_transaction_id' => $transaction['val_id'] ?? null,
                // "amount" is in BDT; "currency_amount" is in the currency of the payment.
                'amount' => $transaction['currency_amount'] ?? $transaction['amount'] ?? null,
                'response' => $transaction,
            ];
        }

        return [
            'status' => match ($fallbackStatus) {
                'FAILED' => PaymentStatus::FAILED,
                'CANCELLED' => PaymentStatus::CANCELLED,
                default => PaymentStatus::PENDING,
            },
            'message' => $message,
            'response' => $transaction ?: null,
        ];
    }
}
