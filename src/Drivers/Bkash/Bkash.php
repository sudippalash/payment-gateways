<?php

namespace Sudip\PaymentGateway\Drivers\Bkash;

use Sudip\PaymentGateway\Drivers\Driver;

/**
 * bKash tokenized checkout (v1.2.0-beta). pg_transaction_id is the paymentID pay() answers.
 * It has no ipn_url: its webhook is set up with bKash, not per payment.
 */
class Bkash extends Driver
{
    use BkashTrait;

    protected string $gateway = 'bkash';

    public function pay(array $credentials, array $payment): array
    {
        $data = $this->authorised($credentials)->post($this->url('/create'), [
            'mode' => '0011',
            'intent' => 'sale',
            'payerReference' => 'Customer',
            'callbackURL' => $payment['callback_url'],
            'amount' => $this->amount($payment['amount']),
            'currency' => $payment['currency'],
            'merchantInvoiceNumber' => $payment['transaction_id'],
        ])->throw()->json() ?? [];

        return [
            'success' => filled($data['bkashURL'] ?? null) && filled($data['paymentID'] ?? null),
            'message' => $data['statusMessage'] ?? null,
            'url' => $data['bkashURL'] ?? null,
            'pg_transaction_id' => $data['paymentID'] ?? null,
            'response' => $data,
        ];
    }

    public function callback(array $credentials, array $payment, array $data): array
    {
        $paymentId = $this->paymentId($payment, $data);
        $status = $data['status'] ?? null;

        // shortcut: bKash has no answer for these but "not completed", so the callback's word is taken; it isn't signed.
        if ($status === 'cancel' || $status === 'failure') {
            return [
                'status' => $status === 'cancel' ? 'cancelled' : 'failed',
                'message' => "bKash sent the customer back with \"{$status}\".",
                'response' => null,
            ];
        }

        $http = $this->authorised($credentials);

        // The customer approved: the money moves only when the payment is executed.
        $executed = $status === 'success' ? $http->post($this->url('/execute'), ['paymentID' => $paymentId])->json() : null;

        // Executed before (bKash refuses a second execute), or no word from the customer: the status is asked.
        return $this->answer($paymentId, $this->completed($executed) ? $executed : $this->status($http, $paymentId));
    }

    public function verify(array $credentials, array $payment): array
    {
        $paymentId = $this->paymentId($payment);

        return $this->answer($paymentId, $this->status($this->authorised($credentials), $paymentId));
    }

    public function refund(array $credentials, array $refundData): array
    {
        $paymentId = $this->paymentId($refundData);
        $http = $this->authorised($credentials);
        $paid = $this->status($http, $paymentId);

        if (! $this->completed($paid)) {
            return ['status' => 'failed', 'message' => 'bKash has no completed payment to refund.', 'response' => $paid];
        }

        $data = $http->post($this->url('/payment/refund'), [
            'paymentID' => $paymentId,
            'trxID' => $paid['trxID'],
            'sku' => $refundData['transaction_id'] ?? $paymentId,
            'amount' => $this->amount($refundData['refund_amount']),
            'reason' => $refundData['refund_reason'] ?? 'Refund',
        ])->throw()->json() ?? [];

        $done = ($data['transactionStatus'] ?? null) === 'Completed' && filled($data['refundTrxID'] ?? null);

        return [
            'status' => $done ? 'refunded' : 'failed',
            'message' => $data['statusMessage'] ?? null,
            'pg_transaction_id' => $data['refundTrxID'] ?? null,
            'amount' => $data['amount'] ?? $refundData['refund_amount'],
            'response' => $data,
        ];
    }

    public function verifyRefund(array $credentials, array $refundData): array
    {
        $paymentId = $this->paymentId($refundData);
        $http = $this->authorised($credentials);
        $paid = $this->status($http, $paymentId);

        if (! $this->completed($paid)) {
            return ['status' => 'failed', 'message' => 'bKash has no completed payment for this refund.', 'response' => $paid];
        }

        // The refund call without an amount is bKash's refund status query: nothing is given back.
        $data = $http->post($this->url('/payment/refund'), [
            'paymentID' => $paymentId,
            'trxID' => $paid['trxID'],
        ])->throw()->json() ?? [];

        $done = ($data['transactionStatus'] ?? null) === 'Completed' && filled($data['refundTrxID'] ?? null);

        return [
            'status' => $done ? 'refunded' : 'failed',
            'message' => $data['statusMessage'] ?? $data['errorMessage'] ?? null,
            'pg_transaction_id' => $data['refundTrxID'] ?? null,
            'amount' => $data['amount'] ?? null,
            'response' => $data,
        ];
    }
}
