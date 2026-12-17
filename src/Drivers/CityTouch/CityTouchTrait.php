<?php

namespace Sudip\PaymentGateway\Drivers\CityTouch;

trait CityTouchTrait
{
    /**
     * Ask CityTouch what became of the transaction with this id (its citySecureToken).
     */
    protected function validate(array $credentials, string $token): array
    {
        $data = $this->http()->post($this->url('/CityBank/merchant/validatetrn'), [
            'loginname' => $credentials['loginname'],
            'login_password' => $credentials['login_password'],
            'citySecureToken' => $token,
        ])->throw()->json() ?? [];

        return [
            'status' => ($data['txnStatus'] ?? null) == '1' ? 'paid' : 'failed',
            'message' => null,
            // shortcut: if the answer doesn't name the payment, only the amount ties it to this one; always pass amount.
            'transaction_id' => $data['merchanRefNo'] ?? null,
            'pg_transaction_id' => $data['transactionId'] ?? $token,
            'amount' => $data['txnamount'] ?? null,
            'response' => $data,
        ];
    }
}
