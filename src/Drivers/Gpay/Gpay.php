<?php

namespace Sudip\PaymentGateway\Drivers\Gpay;

use Illuminate\Support\Str;
use InvalidArgumentException;
use Sudip\PaymentGateway\Drivers\Driver;

/**
 * Gpay. An order is known by its number and its date, so pass the payment's
 * created_at to every call (today is taken without one). One refund per payment; the
 * refund needs an id. The callback and the IPN are only a hint: callback()
 * and ipn() ask the status like verify() (the Driver defaults).
 */
class Gpay extends Driver
{
    use GpayTrait;

    protected string $gateway = 'gpay';

    public function pay(array $credentials, array $payment): array
    {
        $data = $this->call($credentials, '/opp/Ecommerce/CreateOrder.djson', [
            'merchantId' => $credentials['merchant_id'],
            'counterNo' => $credentials['counter_no'],
            'orderAmt' => $this->amount($payment['amount']),
            'orderNo' => $payment['transaction_id'],
            'orderDate' => $this->date($payment),
            'orderTime' => now('Asia/Dhaka')->format('His'),
            'goodsName' => 'Payment',
            'goodsDesc' => $payment['description'] ?? 'Payment '.$payment['transaction_id'],
            // The order can be paid for 20 minutes.
            'validUnit' => '00',
            'validNum' => '20',
            'succNotifyUrl' => $payment['callback_url'],
            'failNotifyUrl' => $payment['callback_url'],
            'cancelNotifyUrl' => $payment['callback_url'],
            'bnkNotifyUrl' => $payment['ipn_url'] ?? null,
        ]);

        return [
            'success' => $this->ok($data) && filled($data['pagReturnUrl'] ?? null),
            'message' => $data['rspMessage'] ?? null,
            'url' => $data['pagReturnUrl'] ?? null,
            'pg_transaction_id' => $data['tradeNo'] ?? null,
            'response' => $data,
        ];
    }

    public function verify(array $credentials, array $payment): array
    {
        $data = $this->call($credentials, '/opp/Ecommerce/QryPaymentSts.djson', [
            'merchantId' => $credentials['merchant_id'],
            'orderNo' => $payment['transaction_id'],
            'orderDate' => $this->date($payment),
        ]);

        return [
            'status' => ! $this->ok($data) ? 'pending' : match ($data['payStatus'] ?? null) {
                'S' => 'paid',
                'F' => 'failed',
                'C' => 'cancelled',
                default => 'pending',
            },
            'message' => $data['rspMessage'] ?? null,
            'transaction_id' => $data['orderNo'] ?? null,
            'pg_transaction_id' => $data['tradeNo'] ?? null,
            'amount' => $data['orderAmt'] ?? null,
            'response' => $data,
        ];
    }

    public function refund(array $credentials, array $refundData): array
    {
        $order = [
            'refundOrderNo' => $refundData['refund_id'] ?? throw new InvalidArgumentException('Gpay needs a refund_id for the refund.'),
            'refundOrderDate' => now('Asia/Dhaka')->format('Ymd'),
        ];

        $data = $this->call($credentials, '/opp/Ecommerce/RefundOrder.djson', $order + [
            'merchantId' => $credentials['merchant_id'],
            'originOrderNo' => $refundData['transaction_id'],
            'originOrderDate' => $this->date($refundData),
            'refundAmt' => $this->amount($refundData['refund_amount']),
            'refundReason' => Str::limit($refundData['refund_reason'] ?? 'Refund', 125),
        ]);

        $status = $this->ok($data) ? ($data['refundStatus'] ?? null) : null;

        // Still processing: ask once more.
        if ($status === 'P') {
            $asked = $this->call($credentials, '/opp/Ecommerce/QryRefundSts.djson', $order);
            $status = $this->ok($asked) ? ($asked['refundStatus'] ?? $status) : $status;
        }

        return [
            'status' => match ($status) {
                'S' => 'refunded',
                'P' => 'pending',
                default => 'failed',
            },
            'message' => $data['rspMessage'] ?? null,
            'pg_transaction_id' => $data['tradeNo'] ?? null,
            'amount' => $refundData['refund_amount'],
            'response' => $data,
        ];
    }

    public function verifyRefund(array $credentials, array $refundData): array
    {
        // A refund is known by its number and the day it was made, like an order.
        $data = $this->call($credentials, '/opp/Ecommerce/QryRefundSts.djson', [
            'refundOrderNo' => $refundData['refund_id'] ?? throw new InvalidArgumentException('Gpay needs the refund_id that refund() was given.'),
            'refundOrderDate' => $this->date(['created_at' => $refundData['refund_created_at'] ?? null]),
        ]);

        return [
            'status' => ! $this->ok($data) ? 'pending' : match ($data['refundStatus'] ?? null) {
                'S' => 'refunded',
                'F' => 'failed',
                default => 'pending',
            },
            'message' => $data['rspMessage'] ?? null,
            'pg_transaction_id' => $data['tradeNo'] ?? null,
            'amount' => $data['refundAmt'] ?? null,
            'response' => $data,
        ];
    }
}
