<?php

namespace Sudip\PaymentGateway\Drivers\MtbQr;

use InvalidArgumentException;
use Sudip\PaymentGateway\Drivers\Driver;

/**
 * MTB Dynamic QR. There is no hosted page, no callback and no IPN from the
 * bank: pay() answers the text of a QR code to show, and the app asks
 * verify() until it is paid (callback() and ipn() do the same, the Driver
 * defaults). pg_transaction_id is MTB's tranId. No refund API.
 */
class MtbQr extends Driver
{
    use MtbQrTrait;

    protected string $gateway = 'mtbqr';

    public function pay(array $credentials, array $payment): array
    {
        $amount = $this->amount($payment['amount']);

        $data = $this->call($credentials, '/api/transaction/generateDynamicQr', [
            'mid' => $credentials['mid'],
            'invoiceRef' => $payment['transaction_id'],
            'amount' => $amount,
            'checksum' => sha1("mid={$credentials['mid']}&invoiceRef={$payment['transaction_id']}&amount={$amount}"),
        ]);

        // Both come Base64 encoded.
        $tranId = base64_decode($data['Details']['tranId'] ?? '');
        $qr = base64_decode($data['Details']['qrPayload'] ?? '');

        return [
            'success' => ($data['RespCode'] ?? null) === '000' && $tranId && $qr,
            'message' => $data['RespDesc'] ?? null,
            'qr' => $qr ?: null,
            'pg_transaction_id' => $tranId ?: null,
            'response' => $data,
        ];
    }

    public function verify(array $credentials, array $payment): array
    {
        $tranId = $payment['pg_transaction_id'] ?? throw new InvalidArgumentException('MTB QR needs the pg_transaction_id that pay() answered.');

        // userid goes into the checksum the way it is sent: Base64 encoded.
        $data = $this->call($credentials, '/api/transaction/dynamicQRStatus', [
            'tranId' => $tranId,
            'checksum' => sha1("tranId={$tranId}&userid=".base64_encode($credentials['userid'])),
        ]);

        // Until the QR is paid MTB answers code 999 with status "In Progress": pending, not an error.
        return [
            'status' => ($data['Details']['qrStatus'] ?? null) === 'Accepted' ? 'paid' : 'pending',
            'message' => $data['RespDesc'] ?? null,
            'transaction_id' => $data['Details']['invoiceRef'] ?? null,
            'pg_transaction_id' => $tranId,
            'amount' => $data['Details']['amount'] ?? null,
            'response' => $data,
        ];
    }
}
