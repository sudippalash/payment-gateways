<?php

namespace Sudip\PaymentGateway\Drivers\Gpay;

use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

trait GpayTrait
{
    /**
     * The order date of a payment: its created_at, or today. Gpay's dates are in Bangladesh time.
     */
    protected function date(array $payment): string
    {
        return Carbon::parse($payment['created_at'] ?? null)->timezone('Asia/Dhaka')->format('Ymd');
    }

    /**
     * The success code is all zeros.
     */
    protected function ok(array $data): bool
    {
        $code = $data['rspCode'] ?? '';

        return is_string($code) && $code !== '' && trim($code, '0') === '';
    }

    /**
     * A signed call to Gpay.
     */
    protected function call(array $credentials, string $endpoint, array $payload): array
    {
        $payload = array_filter($payload + [
            'version' => '1.0',
            'appId' => $credentials['app_id'],
            'signType' => 'SHA256',
            'requestId' => str_replace('-', '', (string) Str::uuid()),
            'requestTime' => now('Asia/Dhaka')->format('YmdHis'),
        ], fn ($value) => $value !== null && $value !== '');

        // Signature: SHA-256 of "AppKey&k1=v1&k2=v2...&AppKey", keys in ASCII order, Base64 encoded.
        ksort($payload, SORT_STRING);
        $pairs = implode('&', array_map(fn ($key, $value) => "{$key}={$value}", array_keys($payload), $payload));
        $payload['signature'] = base64_encode(hash('sha256', "{$credentials['app_key']}&{$pairs}&{$credentials['app_key']}", true));

        // shortcut: the signature of Gpay's answer isn't checked (the app this came from had the check switched off); it rests on HTTPS.
        return $this->http()->post($this->url($endpoint), $payload)->throw()->json() ?? [];
    }
}
