<?php

namespace Sudip\PaymentGateway\Drivers\SslCommerz;

trait SslCommerzTrait
{
    /**
     * What SSLCommerz knows about a val_id.
     */
    protected function validation(array $credentials, string $valId): array
    {
        return $this->http()->get($this->url('/validator/api/validationserverAPI.php'), [
            'val_id' => $valId,
            'store_id' => $credentials['store_id'],
            'store_passwd' => $credentials['store_password'],
            'format' => 'json',
            'v' => 1,
        ])->throw()->json() ?? [];
    }

    protected function valid(array $transaction): bool
    {
        return in_array($transaction['status'] ?? null, ['VALID', 'VALIDATED'], true);
    }

    /**
     * The answer for a transaction SSLCommerz described; when it isn't a paid one, $status says what it is instead.
     */
    protected function answer(array $transaction, ?string $status, ?string $message): array
    {
        if ($this->valid($transaction)) {
            return [
                'status' => 'paid',
                'message' => null,
                'transaction_id' => $transaction['tran_id'] ?? null,
                'pg_transaction_id' => $transaction['val_id'] ?? null,
                // "amount" is in BDT; currency_amount is in the currency that was asked.
                'amount' => $transaction['currency_amount'] ?? $transaction['amount'] ?? null,
                'response' => $transaction,
            ];
        }

        return [
            'status' => match ($status) {
                'FAILED' => 'failed',
                'CANCELLED' => 'cancelled',
                default => 'pending',
            },
            'message' => $message,
            'response' => $transaction ?: null,
        ];
    }
}
