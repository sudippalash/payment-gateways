<?php

namespace Sudip\PaymentGateway\Facades;

use Illuminate\Support\Facades\Facade;
use Sudip\PaymentGateway\Contracts\PaymentInterface;
use Sudip\PaymentGateway\PaymentManager;

/**
 * @method static array gateways()
 * @method static PaymentInterface driver(string $gateway)
 * @method static array pay(string $gateway, array $credentials, array $payment)
 * @method static array callback(string $gateway, array $credentials, array $payment, array $data)
 * @method static array ipn(string $gateway, array $credentials, array $payment, array $data)
 * @method static array verify(string $gateway, array $credentials, array $payment)
 * @method static array refund(string $gateway, array $credentials, array $payment, array $refund)
 *
 * @see PaymentManager
 */
class Payment extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return PaymentManager::class;
    }
}
