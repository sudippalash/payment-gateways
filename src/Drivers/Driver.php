<?php

namespace Sudip\PaymentGateway\Drivers;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Sudip\PaymentGateway\Contracts\PaymentInterface;
use Sudip\PaymentGateway\PaymentStatus;

/**
 * Base class of the gateway drivers: default implementations and shared helpers.
 *
 * Each gateway has its own folder with a driver class (the calls of
 * PaymentInterface) and a trait (how to talk to the gateway: signing, tokens, requests).
 */
abstract class Driver implements PaymentInterface
{
    /**
     * The gateway's key in config/payment-gateway.php, e.g. "bkash".
     */
    protected string $gateway;

    /**
     * Default: the callback data is not trusted, so the payment status is asked from the gateway.
     */
    public function callback(array $credentials, array $payment, array $data): array
    {
        return $this->verify($credentials, $payment);
    }

    /**
     * Default: the gateway notifies the server with the same data as the callback.
     */
    public function ipn(array $credentials, array $payment, array $data): array
    {
        return $this->callback($credentials, $payment, $data);
    }

    /**
     * Default for gateways without a refund API.
     */
    public function refund(array $credentials, array $refundData): array
    {
        return $this->refundNotSupported();
    }

    /**
     * Default for gateways without a refund API. A driver that implements refund() must implement this too.
     */
    public function verifyRefund(array $credentials, array $refundData): array
    {
        return $this->refundNotSupported();
    }

    protected function refundNotSupported(): array
    {
        return [
            'status' => PaymentStatus::FAILED,
            'message' => $this->gatewayName().' has no refund API.',
            'response' => null,
        ];
    }

    protected function gatewayName(): string
    {
        return config("payment-gateway.gateways.{$this->gateway}.name");
    }

    /**
     * The gateway's base URL followed by the path. The sandbox URL is used when sandbox mode is on.
     *
     * @param  string  $urlKey  The URL to use from the gateway's config, e.g. "api_url".
     */
    protected function url(string $path = '', string $urlKey = 'url'): string
    {
        if (config('payment-gateway.sandbox')) {
            $urlKey = "sandbox_{$urlKey}";
        }

        return config("payment-gateway.gateways.{$this->gateway}.{$urlKey}").$path;
    }

    protected function http(): PendingRequest
    {
        return Http::timeout(config('payment-gateway.timeout'));
    }

    /**
     * An amount with two decimals, e.g. "500.00".
     */
    protected function formatAmount(mixed $amount): string
    {
        return number_format((float) $amount, 2, '.', '');
    }

    /**
     * The value of a required key.
     *
     * @throws InvalidArgumentException when the key is missing or empty.
     */
    protected function requireValue(array $data, string $key, string $errorMessage): mixed
    {
        $value = $data[$key] ?? null;

        if (blank($value)) {
            throw new InvalidArgumentException($errorMessage);
        }

        return $value;
    }

    /**
     * An HTML page that posts the fields to the gateway as soon as it loads.
     */
    protected function autoSubmitForm(string $url, array $fields): string
    {
        $inputs = '';
        foreach ($fields as $name => $value) {
            $inputs .= '<input type="hidden" name="'.e($name).'" value="'.e($value).'">';
        }

        return '<!DOCTYPE html><html><head><title>Redirecting...</title></head>'
            .'<body onload="document.forms[0].submit()">'
            .'<form method="POST" action="'.e($url).'">'.$inputs
            .'<noscript><button type="submit">Continue to payment</button></noscript>'
            .'</form></body></html>';
    }
}
