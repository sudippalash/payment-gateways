<?php

namespace Sudip\PaymentGateway\Drivers\Brac;

use Illuminate\Support\Arr;

trait BracTrait
{
    /**
     * Fields CyberSource takes without a signature.
     */
    protected const UNSIGNED = [
        'override_custom_cancel_page', 'bill_to_forename', 'bill_to_surname', 'bill_to_address_line1', 'bill_to_address_city',
        'bill_to_address_state', 'bill_to_address_postal_code', 'bill_to_address_country', 'bill_to_email',
    ];

    /**
     * Secure Acceptance signature: HMAC-SHA256 of "name=value,..." over the fields named in signed_field_names.
     */
    protected function sign(array $fields, string $secretKey): string
    {
        $data = [];
        foreach (explode(',', $fields['signed_field_names']) as $name) {
            $data[] = $name.'='.($fields[$name] ?? '');
        }

        return base64_encode(hash_hmac('sha256', implode(',', $data), $secretKey, true));
    }

    /**
     * A call to the CyberSource REST API, with its HTTP signature.
     */
    protected function api(array $credentials, string $method, string $path, ?array $body = null): array
    {
        $url = $this->url($path, 'api_url');
        $json = $body === null ? null : json_encode($body, JSON_UNESCAPED_SLASHES);

        $signed = [
            '(request-target)' => $method.' '.parse_url($url, PHP_URL_PATH),
            'host' => parse_url($url, PHP_URL_HOST),
            'v-c-date' => gmdate('D, d M Y H:i:s').' GMT',
            'v-c-merchant-id' => $credentials['merchant_id'],
        ];

        if ($json !== null) {
            $signed['digest'] = 'SHA-256='.base64_encode(hash('sha256', $json, true));
        }

        $lines = array_map(fn ($name, $value) => "{$name}: {$value}", array_keys($signed), $signed);
        $signature = base64_encode(hash_hmac('sha256', implode("\n", $lines), base64_decode($credentials['shared_secret']), true));

        $http = $this->http()->withHeaders(Arr::except($signed, '(request-target)') + [
            'signature' => sprintf('keyid="%s", algorithm="HmacSHA256", headers="%s", signature="%s"', $credentials['key_id'], implode(' ', array_keys($signed)), $signature),
        ]);

        // The body is sent as the exact text the digest was made of.
        $response = $json === null ? $http->get($url) : $http->withBody($json, 'application/json')->post($url);

        return $response->throw()->json() ?? [];
    }
}
