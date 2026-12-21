<?php

namespace Sudip\PaymentGateway\Drivers\CityTouch;

use Sudip\PaymentGateway\PaymentStatus;

trait CityTouchTrait
{
    /**
     * Ask CityTouch for the status of a transaction. CityTouch calls its id "citySecureToken".
     */
    protected function fetchTransaction(array $credentials, string $transactionId): array
    {
        $response = $this->http()->post($this->url('/CityBank/merchant/validatetrn'), [
            'loginname' => $credentials['loginname'],
            'login_password' => $credentials['login_password'],
            'citySecureToken' => $transactionId,
        ])->throw()->json() ?? [];

        $isPaid = (string) ($response['txnStatus'] ?? '') === '1';

        return [
            'status' => $isPaid ? PaymentStatus::PAID : PaymentStatus::FAILED,
            'message' => null,
            // Note: when the response doesn't name the payment, only the amount ties it to
            // this payment, so always compare the amount.
            'transaction_id' => $response['merchanRefNo'] ?? null,
            'pg_transaction_id' => $response['transactionId'] ?? $transactionId,
            'amount' => $response['txnamount'] ?? null,
            'response' => $response,
        ];
    }
}
