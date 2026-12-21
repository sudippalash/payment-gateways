<?php

namespace Sudip\PaymentGateway\Drivers\SslCommerz;

use InvalidArgumentException;
use Sudip\PaymentGateway\Drivers\Driver;

/**
 * SSLCommerz (API v4). pg_transaction_id is the val_id, which callback(), ipn() and verify() answer; pay() has none.
 */
class SslCommerz extends Driver
{
    use SslCommerzTrait;

    protected string $gateway = 'sslcommerz';

    public function pay(array $credentials, array $payment): array
    {
        $response = $this->http()->asForm()->post($this->url('/gwprocess/v4/api.php'), [
            'store_id' => $credentials['store_id'],
            'store_passwd' => $credentials['store_password'],
            'tran_id' => $payment['transaction_id'],
            'total_amount' => $this->amount($payment['amount']),
            'currency' => $payment['currency'],
            'success_url' => $payment['callback_url'],
            'fail_url' => $payment['callback_url'],
            'cancel_url' => $payment['callback_url'],
            'ipn_url' => $payment['ipn_url'] ?? '',
            'emi_option' => 0,
            'cus_name' => $payment['name'] ?? 'Customer',
            'cus_email' => $payment['email'] ?? '',
            'cus_phone' => $payment['phone'] ?? '',
            // The gateway insists on an address.
            'cus_add1' => 'Dhaka',
            'cus_city' => 'Dhaka',
            'cus_state' => 'Dhaka',
            'cus_postcode' => '1212',
            'cus_country' => 'Bangladesh',
            'shipping_method' => 'NO',
            'num_of_item' => 1,
            'product_name' => $payment['description'] ?? 'Payment',
            'product_category' => 'General',
            'product_profile' => 'general',
        ])->throw();

        return [
            'success' => filled($response->json('GatewayPageURL')),
            'message' => $response->json('failedreason'),
            'url' => $response->json('GatewayPageURL'),
            'response' => $response->json(),
        ];
    }

    /**
     * The callback and the IPN bring a val_id, which is validated with SSLCommerz.
     */
    public function callback(array $credentials, array $payment, array $data): array
    {
        $validation = filled($data['val_id'] ?? null) ? $this->validation($credentials, $data['val_id']) : null;

        // shortcut: without a valid val_id, failed and cancelled are the callback's own word, which isn't signed; check its verify_sign if a forged "failed" matters.
        return $this->answer($validation ?? [], $data['status'] ?? null, $data['error'] ?? null);
    }

    /**
     * Asked by the payment's id, so it works for a payment whose callback never arrived.
     */
    public function verify(array $credentials, array $payment): array
    {
        $data = $this->http()->get($this->url('/validator/api/merchantTransIDvalidationAPI.php'), [
            'tran_id' => $payment['transaction_id'],
            'store_id' => $credentials['store_id'],
            'store_passwd' => $credentials['store_password'],
            'format' => 'json',
            'v' => 1,
        ])->throw()->json() ?? [];

        // One per attempt: the paid one if there is one, else the last.
        $attempts = collect($data['element'] ?? []);
        $attempt = $attempts->first(fn ($attempt) => $this->valid($attempt)) ?? $attempts->last() ?? [];

        return ['response' => $data] + $this->answer($attempt, $attempt['status'] ?? null, $attempt['error'] ?? null);
    }

    public function refund(array $credentials, array $refundData): array
    {
        // The refund goes by the bank's id, which only the validation knows.
        $bankId = $this->validation($credentials, $refundData['pg_transaction_id'])['bank_tran_id'] ?? null;

        if (! $bankId) {
            return ['status' => 'failed', 'message' => 'SSLCommerz does not know this payment.', 'response' => null];
        }

        $data = $this->http()->get($this->url('/validator/api/merchantTransIDvalidationAPI.php'), [
            'bank_tran_id' => $bankId,
            'refund_trans_id' => $refundData['refund_id'] ?? null,
            'refund_amount' => $this->amount($refundData['refund_amount']),
            'refund_remarks' => $refundData['refund_reason'] ?? 'Refund',
            'store_id' => $credentials['store_id'],
            'store_passwd' => $credentials['store_password'],
            'format' => 'json',
            'v' => 1,
        ])->throw()->json() ?? [];

        $done = ($data['status'] ?? null) === 'success' && filled($data['refund_ref_id'] ?? null);

        return [
            'status' => $done ? 'refunded' : 'failed',
            'message' => $data['errorReason'] ?? null,
            'pg_transaction_id' => $data['refund_ref_id'] ?? null,
            'amount' => $refundData['refund_amount'],
            'response' => $data,
        ];
    }

    public function verifyRefund(array $credentials, array $refundData): array
    {
        $refundId = $refundData['refund_pg_transaction_id']
            ?? throw new InvalidArgumentException('SSLCommerz needs the refund_pg_transaction_id that refund() answered.');

        $data = $this->http()->get($this->url('/validator/api/merchantTransIDvalidationAPI.php'), [
            'refund_ref_id' => $refundId,
            'store_id' => $credentials['store_id'],
            'store_passwd' => $credentials['store_password'],
            'format' => 'json',
        ])->throw()->json() ?? [];

        return [
            'status' => match ($data['status'] ?? null) {
                'refunded' => 'refunded',
                'processing' => 'pending',
                default => 'failed',
            },
            'message' => $data['errorReason'] ?? null,
            'pg_transaction_id' => $data['refund_ref_id'] ?? $refundId,
            'response' => $data,
        ];
    }
}
