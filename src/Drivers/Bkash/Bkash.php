<?php

namespace Sudip\PaymentGateway\Drivers\Bkash;

use Sudip\PaymentGateway\Drivers\Driver;
use Sudip\PaymentGateway\PaymentStatus;

/**
 * bKash tokenized checkout (API v1.2.0-beta).
 *
 * pg_transaction_id is bKash's paymentID, returned by pay().
 * bKash takes no IPN URL per payment: its webhook is set up in the bKash merchant panel.
 */
class Bkash extends Driver
{
    use BkashTrait;

    protected string $gateway = 'bkash';

    public function pay(array $credentials, array $payment): array
    {
        $response = $this->authorizedRequest($credentials)->post($this->url('/create'), [
            'mode' => '0011',
            'intent' => 'sale',
            'payerReference' => 'Customer',
            'callbackURL' => $payment['callback_url'],
            'amount' => $this->formatAmount($payment['amount']),
            'currency' => $payment['currency'],
            'merchantInvoiceNumber' => $payment['transaction_id'],
        ])->throw()->json() ?? [];

        $paymentUrl = $response['bkashURL'] ?? null;
        $paymentId = $response['paymentID'] ?? null;

        return [
            'success' => filled($paymentUrl) && filled($paymentId),
            'message' => $response['statusMessage'] ?? null,
            'url' => $paymentUrl,
            'pg_transaction_id' => $paymentId,
            'response' => $response,
        ];
    }

    public function callback(array $credentials, array $payment, array $data): array
    {
        $paymentId = $this->getPaymentId($payment, $data);
        $callbackStatus = $data['status'] ?? null;

        // Note: the bKash callback is not signed, but a cancelled or failed payment can't be
        // confirmed with bKash either (its status only says "not completed"), so it is accepted as sent.
        if ($callbackStatus === 'cancel' || $callbackStatus === 'failure') {
            return [
                'status' => $callbackStatus === 'cancel' ? PaymentStatus::CANCELLED : PaymentStatus::FAILED,
                'message' => "bKash sent the customer back with \"{$callbackStatus}\".",
                'response' => null,
            ];
        }

        $request = $this->authorizedRequest($credentials);

        // The customer approved the payment. The money only moves once the payment is executed.
        if ($callbackStatus === 'success') {
            $executed = $request->post($this->url('/execute'), ['paymentID' => $paymentId])->json();

            if ($this->isCompleted($executed)) {
                return $this->paymentResult($paymentId, $executed);
            }
        }

        // The payment was executed before (bKash refuses a second execute), or the callback
        // has no status: ask bKash for the payment status.
        return $this->paymentResult($paymentId, $this->fetchPaymentStatus($request, $paymentId));
    }

    public function verify(array $credentials, array $payment): array
    {
        $paymentId = $this->getPaymentId($payment);
        $status = $this->fetchPaymentStatus($this->authorizedRequest($credentials), $paymentId);

        return $this->paymentResult($paymentId, $status);
    }

    public function refund(array $credentials, array $refundData): array
    {
        $paymentId = $this->getPaymentId($refundData);
        $request = $this->authorizedRequest($credentials);
        $payment = $this->fetchPaymentStatus($request, $paymentId);

        if (! $this->isCompleted($payment)) {
            return [
                'status' => PaymentStatus::FAILED,
                'message' => 'bKash has no completed payment to refund.',
                'response' => $payment,
            ];
        }

        $response = $request->post($this->url('/payment/refund'), [
            'paymentID' => $paymentId,
            'trxID' => $payment['trxID'],
            'sku' => $refundData['transaction_id'] ?? $paymentId,
            'amount' => $this->formatAmount($refundData['refund_amount']),
            'reason' => $refundData['refund_reason'] ?? 'Refund',
        ])->throw()->json() ?? [];

        return $this->refundResult($response, $refundData['refund_amount']);
    }

    public function verifyRefund(array $credentials, array $refundData): array
    {
        $paymentId = $this->getPaymentId($refundData);
        $request = $this->authorizedRequest($credentials);
        $payment = $this->fetchPaymentStatus($request, $paymentId);

        if (! $this->isCompleted($payment)) {
            return [
                'status' => PaymentStatus::FAILED,
                'message' => 'bKash has no completed payment for this refund.',
                'response' => $payment,
            ];
        }

        // The refund endpoint called without an amount is bKash's refund status query: nothing is refunded.
        $response = $request->post($this->url('/payment/refund'), [
            'paymentID' => $paymentId,
            'trxID' => $payment['trxID'],
        ])->throw()->json() ?? [];

        return $this->refundResult($response);
    }
}
