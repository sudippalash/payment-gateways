<?php

namespace Sudip\PaymentGateway\Drivers\Gpay;

use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

trait GpayTrait
{
    /**
     * A date in Gpay's format (Ymd, Bangladesh time). Today when $date is null.
     */
    protected function formatDate(mixed $date): string
    {
        return Carbon::parse($date)->timezone('Asia/Dhaka')->format('Ymd');
    }

    /**
     * Gpay's success code is all zeros, e.g. "000000".
     */
    protected function isSuccessful(array $response): bool
    {
        $code = $response['rspCode'] ?? '';

        return is_string($code) && $code !== '' && trim($code, '0') === '';
    }

    /**
     * A signed request to Gpay.
     *
     * The signature is SHA-256 of "AppKey&key1=value1&key2=value2...&AppKey",
     * with the keys in ASCII order, Base64 encoded.
     *
     * Note: the signature of Gpay's response is not checked; the connection relies on HTTPS.
     */
    protected function signedRequest(array $credentials, string $endpoint, array $payload): array
    {
        $payload += [
            'version' => '1.0',
            'appId' => $credentials['app_id'],
            'signType' => 'SHA256',
            'requestId' => str_replace('-', '', (string) Str::uuid()),
            'requestTime' => now('Asia/Dhaka')->format('YmdHis'),
        ];

        // Empty values are left out: they are neither sent nor signed.
        $payload = array_filter($payload, fn ($value) => $value !== null && $value !== '');

        ksort($payload, SORT_STRING);

        $pairs = [];
        foreach ($payload as $key => $value) {
            $pairs[] = "{$key}={$value}";
        }

        $appKey = $credentials['app_key'];
        $payload['signature'] = base64_encode(hash('sha256', $appKey.'&'.implode('&', $pairs).'&'.$appKey, true));

        return $this->http()->post($this->url($endpoint), $payload)->throw()->json() ?? [];
    }
}
