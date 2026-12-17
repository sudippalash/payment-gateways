<?php

namespace Sudip\PaymentGateway\Drivers\CityTouch;

use InvalidArgumentException;
use Sudip\PaymentGateway\Drivers\Driver;

/**
 * City Bank CityTouch. Whole amounts only; no IPN and no refund API.
 * pg_transaction_id is the transactionId the callback brings.
 */
class CityTouch extends Driver
{
    use CityTouchTrait;

    protected string $gateway = 'citytouch';

    public function pay(array $credentials, array $payment): array
    {
        if (floor((float) $payment['amount']) != (float) $payment['amount']) {
            throw new InvalidArgumentException('CityTouch takes whole amounts only.');
        }

        $token = $this->http()->post($this->url('/CityBank/merchant/gettoken'), [
            'loginname' => $credentials['loginname'],
            'login_password' => $credentials['login_password'],
        ])->throw()->json() ?? [];

        if (($token['status'] ?? null) != '100' || blank($token['transactionId'] ?? null)) {
            return ['success' => false, 'message' => 'CityTouch gave no token.', 'response' => $token];
        }

        return [
            'success' => true,
            'message' => null,
            'html' => $this->form($this->url('/CityBank/merchant/userlogin'), [
                'transactionId' => $token['transactionId'],
                'merchanRefNo' => $payment['transaction_id'],
                'txnamount' => (string) (int) $payment['amount'],
                'servicetype' => 'Topup',
                'serviceid' => $payment['phone'] ?? '',
                'resendpoint' => $payment['callback_url'],
            ]),
            'response' => $token,
        ];
    }

    public function callback(array $credentials, array $payment, array $data): array
    {
        return $this->validate($credentials, $data['transactionId'] ?? throw new InvalidArgumentException('The CityTouch callback has no transactionId.'));
    }

    public function verify(array $credentials, array $payment): array
    {
        // shortcut: CityTouch can only be asked by the id its callback brings, so a payment whose callback never arrived can't be checked.
        return $this->validate($credentials, $payment['pg_transaction_id'] ?? throw new InvalidArgumentException('CityTouch needs the pg_transaction_id that callback() answered.'));
    }
}
