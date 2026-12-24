<?php

namespace Sudip\PaymentGateway\Drivers\Gpay;

use Illuminate\Support\Str;
use Sudip\PaymentGateway\Drivers\Driver;
use Sudip\PaymentGateway\PaymentStatus;

/**
 * Gpay.
 *
 * Gpay finds a payment by its transaction_id and its date, so pass the payment's
 * created_at to pay(), callback(), ipn(), verify() and refund() (today is used without one). A refund is found the
 * same way, by its refund_id and its date.
 *
 * Only one refund per payment, and it needs a refund_id.
 * The callback and the IPN only signal that something happened: callback() and
 * ipn() ask the payment status like verify() (the Driver defaults).
 */
class Gpay extends Driver
{
    use GpayTrait;

    protected string $gateway = 'gpay';

    public function pay(array $credentials, array $payment): array
    {
        $response = $this->signedRequest($credentials, '/opp/Ecommerce/CreateOrder.djson', [
            'merchantId' => $credentials['merchant_id'],
            'counterNo' => $credentials['counter_no'],
            'orderAmt' => $this->formatAmount($payment['amount']),
            'orderNo' => $payment['transaction_id'],
            'orderDate' => $this->formatDate($payment['created_at'] ?? null),
            'orderTime' => now('Asia/Dhaka')->format('His'),
            'goodsName' => 'Payment',
            'goodsDesc' => $payment['description'] ?? 'Payment '.$payment['transaction_id'],
            // The customer has 20 minutes to pay.
            'validUnit' => '00',
            'validNum' => '20',
            'succNotifyUrl' => $payment['callback_url'],
            'failNotifyUrl' => $payment['callback_url'],
            'cancelNotifyUrl' => $payment['callback_url'],
            'bnkNotifyUrl' => $payment['ipn_url'] ?? null,
        ]);

        $paymentUrl = $response['pagReturnUrl'] ?? null;

        return [
            'success' => $this->isSuccessful($response) && filled($paymentUrl),
            'message' => $response['rspMessage'] ?? null,
            'url' => $paymentUrl,
            'pg_transaction_id' => $response['tradeNo'] ?? null,
            'response' => $response,
        ];
    }

    public function verify(array $credentials, array $payment): array
    {
        $response = $this->signedRequest($credentials, '/opp/Ecommerce/QryPaymentSts.djson', [
            'merchantId' => $credentials['merchant_id'],
            'orderNo' => $payment['transaction_id'],
            'orderDate' => $this->formatDate($payment['created_at'] ?? null),
        ]);

        $statusCode = $this->isSuccessful($response) ? ($response['payStatus'] ?? null) : null;

        return [
            'status' => match ($statusCode) {
                'S' => PaymentStatus::PAID,
                'F' => PaymentStatus::FAILED,
                'C' => PaymentStatus::CANCELLED,
                default => PaymentStatus::PENDING,
            },
            'message' => $response['rspMessage'] ?? null,
            'transaction_id' => $response['orderNo'] ?? null,
            'pg_transaction_id' => $response['tradeNo'] ?? null,
            'amount' => $response['orderAmt'] ?? null,
            'response' => $response,
        ];
    }

    public function refund(array $credentials, array $refundData): array
    {
        $refund = [
            'refundOrderNo' => $this->requireValue($refundData, 'refund_id', 'Gpay needs a refund_id for the refund.'),
            'refundOrderDate' => now('Asia/Dhaka')->format('Ymd'),
        ];

        $response = $this->signedRequest($credentials, '/opp/Ecommerce/RefundOrder.djson', $refund + [
            'merchantId' => $credentials['merchant_id'],
            'originOrderNo' => $refundData['transaction_id'],
            'originOrderDate' => $this->formatDate($refundData['created_at'] ?? null),
            'refundAmt' => $this->formatAmount($refundData['refund_amount']),
            'refundReason' => Str::limit($refundData['refund_reason'] ?? 'Refund', 125),
        ]);

        $statusCode = $this->isSuccessful($response) ? ($response['refundStatus'] ?? null) : null;

        // The refund is still being processed: ask for its status once more.
        if ($statusCode === 'P') {
            $statusResponse = $this->signedRequest($credentials, '/opp/Ecommerce/QryRefundSts.djson', $refund);

            if ($this->isSuccessful($statusResponse)) {
                $statusCode = $statusResponse['refundStatus'] ?? $statusCode;
            }
        }

        return [
            'status' => $this->refundStatus($statusCode, PaymentStatus::FAILED),
            'message' => $response['rspMessage'] ?? null,
            'pg_transaction_id' => $response['tradeNo'] ?? null,
            'amount' => $refundData['refund_amount'],
            'response' => $response,
        ];
    }

    public function verifyRefund(array $credentials, array $refundData): array
    {
        $response = $this->signedRequest($credentials, '/opp/Ecommerce/QryRefundSts.djson', [
            'refundOrderNo' => $this->requireValue($refundData, 'refund_id', 'Gpay needs the refund_id that refund() was given.'),
            'refundOrderDate' => $this->formatDate($refundData['refund_created_at'] ?? null),
        ]);

        $statusCode = $this->isSuccessful($response) ? ($response['refundStatus'] ?? null) : null;

        return [
            'status' => $this->refundStatus($statusCode, PaymentStatus::PENDING),
            'message' => $response['rspMessage'] ?? null,
            'pg_transaction_id' => $response['tradeNo'] ?? null,
            'amount' => $response['refundAmt'] ?? null,
            'response' => $response,
        ];
    }

    /**
     * Gpay's refund status code (S, P or F) as a package status; $unknownStatus for anything else.
     */
    private function refundStatus(?string $statusCode, string $unknownStatus): string
    {
        return match ($statusCode) {
            'S' => PaymentStatus::REFUNDED,
            'P' => PaymentStatus::PENDING,
            'F' => PaymentStatus::FAILED,
            default => $unknownStatus,
        };
    }
}
