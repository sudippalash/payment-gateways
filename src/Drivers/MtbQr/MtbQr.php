<?php

namespace Sudip\PaymentGateway\Drivers\MtbQr;

use Sudip\PaymentGateway\Drivers\Driver;
use Sudip\PaymentGateway\PaymentStatus;

/**
 * MTB Dynamic QR.
 *
 * There is no payment page, no callback and no IPN. pay() returns the text of
 * a QR code to show, and the app calls verify() until the payment is paid
 * (callback() and ipn() do the same, the Driver defaults).
 *
 * pg_transaction_id is MTB's tranId. No refund API.
 */
class MtbQr extends Driver
{
    use MtbQrTrait;

    protected string $gateway = 'mtbqr';

    public function pay(array $credentials, array $payment): array
    {
        $amount = $this->formatAmount($payment['amount']);
        $invoice = $payment['transaction_id'];

        $response = $this->sendRequest($credentials, '/api/transaction/generateDynamicQr', [
            'mid' => $credentials['mid'],
            'invoiceRef' => $invoice,
            'amount' => $amount,
            'checksum' => sha1("mid={$credentials['mid']}&invoiceRef={$invoice}&amount={$amount}"),
        ]);

        // Both values come Base64 encoded.
        $tranId = base64_decode($response['Details']['tranId'] ?? '');
        $qrText = base64_decode($response['Details']['qrPayload'] ?? '');

        return [
            'success' => ($response['RespCode'] ?? null) === '000' && $tranId !== '' && $qrText !== '',
            'message' => $response['RespDesc'] ?? null,
            'qr' => $qrText !== '' ? $qrText : null,
            'pg_transaction_id' => $tranId !== '' ? $tranId : null,
            'response' => $response,
        ];
    }

    public function verify(array $credentials, array $payment): array
    {
        $tranId = $this->requireValue($payment, 'pg_transaction_id', 'MTB QR needs the pg_transaction_id that pay() answered.');

        // The checksum uses userid the way it is sent: Base64 encoded.
        $response = $this->sendRequest($credentials, '/api/transaction/dynamicQRStatus', [
            'tranId' => $tranId,
            'checksum' => sha1("tranId={$tranId}&userid=".base64_encode($credentials['userid'])),
        ]);

        // Until the QR code is paid, MTB answers code 999 with status "In Progress". That is pending, not an error.
        $isPaid = ($response['Details']['qrStatus'] ?? null) === 'Accepted';

        return [
            'status' => $isPaid ? PaymentStatus::PAID : PaymentStatus::PENDING,
            'message' => $response['RespDesc'] ?? null,
            'transaction_id' => $response['Details']['invoiceRef'] ?? null,
            'pg_transaction_id' => $tranId,
            'amount' => $response['Details']['amount'] ?? null,
            'response' => $response,
        ];
    }
}
