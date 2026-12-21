<?php

namespace Sudip\PaymentGateway\Drivers\CityTouch;

use InvalidArgumentException;
use Sudip\PaymentGateway\Drivers\Driver;

/**
 * City Bank CityTouch.
 *
 * Takes whole amounts only. Has no IPN and no refund API.
 * pg_transaction_id is the transactionId that the callback brings.
 */
class CityTouch extends Driver
{
    use CityTouchTrait;

    protected string $gateway = 'citytouch';

    public function pay(array $credentials, array $payment): array
    {
        $amount = (float) $payment['amount'];

        if ($amount !== floor($amount)) {
            throw new InvalidArgumentException('CityTouch takes whole amounts only.');
        }

        $tokenResponse = $this->http()->post($this->url('/CityBank/merchant/gettoken'), [
            'loginname' => $credentials['loginname'],
            'login_password' => $credentials['login_password'],
        ])->throw()->json() ?? [];

        $token = $tokenResponse['transactionId'] ?? null;

        if ((string) ($tokenResponse['status'] ?? '') !== '100' || blank($token)) {
            return ['success' => false, 'message' => 'CityTouch gave no token.', 'response' => $tokenResponse];
        }

        $form = $this->autoSubmitForm($this->url('/CityBank/merchant/userlogin'), [
            'transactionId' => $token,
            'merchanRefNo' => $payment['transaction_id'],
            'txnamount' => (string) (int) $amount,
            'servicetype' => 'Topup',
            'serviceid' => $payment['phone'] ?? '',
            'resendpoint' => $payment['callback_url'],
        ]);

        return [
            'success' => true,
            'message' => null,
            'html' => $form,
            'response' => $tokenResponse,
        ];
    }

    public function callback(array $credentials, array $payment, array $data): array
    {
        $transactionId = $this->requireValue($data, 'transactionId', 'The CityTouch callback has no transactionId.');

        return $this->fetchTransaction($credentials, $transactionId);
    }

    /**
     * Note: CityTouch can only be asked by the id its callback brings, so a payment
     * whose callback never arrived can't be checked.
     */
    public function verify(array $credentials, array $payment): array
    {
        $transactionId = $this->requireValue($payment, 'pg_transaction_id', 'CityTouch needs the pg_transaction_id that callback() answered.');

        return $this->fetchTransaction($credentials, $transactionId);
    }
}
