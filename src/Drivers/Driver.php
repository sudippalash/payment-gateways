<?php

namespace Sudip\PaymentGateway\Drivers;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use Sudip\PaymentGateway\Contracts\PaymentInterface;

/**
 * What the drivers share. Each gateway has a folder: the driver holds the
 * six calls of PaymentInterface, its trait holds how the gateway is spoken to.
 */
abstract class Driver implements PaymentInterface
{
    /**
     * The gateway's key in config/payment-gateway.php.
     */
    protected string $gateway;

    /**
     * For the gateways whose callback says nothing to trust: the status is asked.
     */
    public function callback(array $credentials, array $payment, array $data): array
    {
        return $this->verify($credentials, $payment);
    }

    /**
     * For the gateways that notify the server with what they send the customer back with.
     */
    public function ipn(array $credentials, array $payment, array $data): array
    {
        return $this->callback($credentials, $payment, $data);
    }

    /**
     * For the gateways without a refund API.
     */
    public function refund(array $credentials, array $refundData): array
    {
        return $this->noRefund();
    }

    /**
     * For the gateways without a refund API. A driver that has refund() has this too.
     */
    public function verifyRefund(array $credentials, array $refundData): array
    {
        return $this->noRefund();
    }

    protected function noRefund(): array
    {
        return [
            'status' => 'failed',
            'message' => config("payment-gateway.gateways.{$this->gateway}.name").' has no refund API.',
            'response' => null,
        ];
    }

    /**
     * The gateway's live or sandbox address, followed by the path.
     */
    protected function url(string $path = '', string $key = 'url'): string
    {
        $key = config('payment-gateway.sandbox') ? "sandbox_{$key}" : $key;

        return config("payment-gateway.gateways.{$this->gateway}.{$key}").$path;
    }

    protected function http(): PendingRequest
    {
        return Http::timeout(config('payment-gateway.timeout'));
    }

    protected function amount(mixed $amount): string
    {
        return number_format((float) $amount, 2, '.', '');
    }

    /**
     * A page that posts the customer to the gateway with the fields.
     */
    protected function form(string $url, array $fields): string
    {
        $inputs = '';
        foreach ($fields as $name => $value) {
            $inputs .= '<input type="hidden" name="'.e($name).'" value="'.e($value).'">';
        }

        return '<!DOCTYPE html><html><head><title>Redirecting...</title></head>'
            .'<body onload="document.forms[0].submit()"><form method="POST" action="'.e($url).'">'.$inputs
            .'<noscript><button type="submit">Continue to payment</button></noscript></form></body></html>';
    }
}
