<?php

namespace Sudip\PaymentGateway\Drivers\SslCommerz;

use Sudip\PaymentGateway\Drivers\Driver;
use Sudip\PaymentGateway\PaymentStatus;

/**
 * SSLCommerz (API v4).
 *
 * pg_transaction_id is SSLCommerz's val_id, returned by callback(), ipn() and verify().
 * pay() returns none.
 */
class SslCommerz extends Driver
{
    use SslCommerzTrait;

    protected string $gateway = 'sslcommerz';

    /**
     * One SSLCommerz endpoint for three things: a payment's status (by tran_id),
     * a refund (by bank_tran_id) and a refund's status (by refund_ref_id).
     */
    private const MERCHANT_API = '/validator/api/merchantTransIDvalidationAPI.php';

    public function pay(array $credentials, array $payment): array
    {
        $response = $this->http()->asForm()->post($this->url('/gwprocess/v4/api.php'), [
            'store_id' => $credentials['store_id'],
            'store_passwd' => $credentials['store_password'],
            'tran_id' => $payment['transaction_id'],
            'total_amount' => $this->formatAmount($payment['amount']),
            'currency' => $payment['currency'],
            'success_url' => $payment['callback_url'],
            'fail_url' => $payment['callback_url'],
            'cancel_url' => $payment['callback_url'],
            'ipn_url' => $payment['ipn_url'] ?? '',
            'emi_option' => 0,
            'cus_name' => $payment['name'] ?? 'Customer',
            'cus_email' => $payment['email'] ?? '',
            'cus_phone' => $payment['phone'] ?? '',
            // SSLCommerz requires a customer address.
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

        $paymentUrl = $response->json('GatewayPageURL');

        return [
            'success' => filled($paymentUrl),
            'message' => $response->json('failedreason'),
            'url' => $paymentUrl,
            'response' => $response->json(),
        ];
    }

    /**
     * The callback brings a val_id, which is validated with SSLCommerz.
     *
     * Note: without a valid val_id, a "failed" or "cancelled" status is taken from the callback
     * as sent; it isn't signed. Check its verify_sign if a forged "failed" matters to you.
     */
    public function callback(array $credentials, array $payment, array $data): array
    {
        $valId = $data['val_id'] ?? null;
        $transaction = filled($valId) ? $this->validateTransaction($credentials, $valId) : [];

        return $this->paymentResult($transaction, $data['status'] ?? null, $data['error'] ?? null);
    }

    /**
     * Looked up by the payment's transaction_id, so it also works when the callback never arrived.
     */
    public function verify(array $credentials, array $payment): array
    {
        $response = $this->http()->get($this->url(self::MERCHANT_API), [
            'tran_id' => $payment['transaction_id'],
            'store_id' => $credentials['store_id'],
            'store_passwd' => $credentials['store_password'],
            'format' => 'json',
            'v' => 1,
        ])->throw()->json() ?? [];

        // SSLCommerz returns one element per payment attempt. Use the paid attempt if there is one, otherwise the last one.
        $attempts = collect($response['element'] ?? []);
        $attempt = $attempts->first(fn (array $attempt) => $this->isValidTransaction($attempt)) ?? $attempts->last() ?? [];

        $result = $this->paymentResult($attempt, $attempt['status'] ?? null, $attempt['error'] ?? null);
        $result['response'] = $response;

        return $result;
    }

    public function refund(array $credentials, array $refundData): array
    {
        $valId = $this->requireValue($refundData, 'pg_transaction_id', 'SSLCommerz needs the pg_transaction_id (val_id) of the payment.');

        // A refund is made by the bank's transaction id, which only the validation API returns.
        $bankTransactionId = $this->validateTransaction($credentials, $valId)['bank_tran_id'] ?? null;

        if (blank($bankTransactionId)) {
            return ['status' => PaymentStatus::FAILED, 'message' => 'SSLCommerz does not know this payment.', 'response' => null];
        }

        $response = $this->http()->get($this->url(self::MERCHANT_API), [
            'bank_tran_id' => $bankTransactionId,
            'refund_trans_id' => $refundData['refund_id'] ?? null,
            'refund_amount' => $this->formatAmount($refundData['refund_amount']),
            'refund_remarks' => $refundData['refund_reason'] ?? 'Refund',
            'store_id' => $credentials['store_id'],
            'store_passwd' => $credentials['store_password'],
            'format' => 'json',
            'v' => 1,
        ])->throw()->json() ?? [];

        $isAccepted = ($response['status'] ?? null) === 'success' && filled($response['refund_ref_id'] ?? null);

        return [
            'status' => $isAccepted ? PaymentStatus::REFUNDED : PaymentStatus::FAILED,
            'message' => $response['errorReason'] ?? null,
            'pg_transaction_id' => $response['refund_ref_id'] ?? null,
            'amount' => $refundData['refund_amount'],
            'response' => $response,
        ];
    }

    public function verifyRefund(array $credentials, array $refundData): array
    {
        $refundId = $this->requireValue($refundData, 'refund_pg_transaction_id', 'SSLCommerz needs the refund_pg_transaction_id that refund() answered.');

        $response = $this->http()->get($this->url(self::MERCHANT_API), [
            'refund_ref_id' => $refundId,
            'store_id' => $credentials['store_id'],
            'store_passwd' => $credentials['store_password'],
            'format' => 'json',
        ])->throw()->json() ?? [];

        return [
            'status' => match ($response['status'] ?? null) {
                'refunded' => PaymentStatus::REFUNDED,
                'processing' => PaymentStatus::PENDING,
                default => PaymentStatus::FAILED,
            },
            'message' => $response['errorReason'] ?? null,
            'pg_transaction_id' => $response['refund_ref_id'] ?? $refundId,
            'response' => $response,
        ];
    }
}
