<?php

namespace Sudip\PaymentGateway\Drivers\Brac;

use Illuminate\Support\Arr;

trait BracTrait
{
    /**
     * Fields CyberSource accepts without a signature.
     */
    protected const UNSIGNED_FIELDS = [
        'override_custom_cancel_page',
        'bill_to_forename',
        'bill_to_surname',
        'bill_to_address_line1',
        'bill_to_address_city',
        'bill_to_address_state',
        'bill_to_address_postal_code',
        'bill_to_address_country',
        'bill_to_email',
    ];

    /**
     * The Secure Acceptance signature: HMAC-SHA256 of "name=value,name=value,..."
     * over the fields listed in signed_field_names, Base64 encoded.
     */
    protected function signFields(array $fields, string $secretKey): string
    {
        $pairs = [];
        foreach (explode(',', $fields['signed_field_names']) as $name) {
            $pairs[] = $name.'='.($fields[$name] ?? '');
        }

        return base64_encode(hash_hmac('sha256', implode(',', $pairs), $secretKey, true));
    }

    protected function hasValidSignature(array $data, string $secretKey): bool
    {
        if (! isset($data['signature'], $data['signed_field_names'])) {
            return false;
        }

        return hash_equals($this->signFields($data, $secretKey), (string) $data['signature']);
    }

    protected function reasonCode(array $transaction): string
    {
        return (string) data_get($transaction, 'applicationInformation.reasonCode', '');
    }

    protected function transactionStatus(array $transaction): ?string
    {
        return data_get($transaction, 'applicationInformation.status');
    }

    protected function totalAmount(array $transaction): mixed
    {
        return data_get($transaction, 'orderInformation.amountDetails.totalAmount');
    }

    /**
     * A request to the CyberSource REST API, signed with an HTTP signature.
     *
     * @param  'get'|'post'  $method
     */
    protected function apiRequest(array $credentials, string $method, string $path, ?array $body = null): array
    {
        $url = $this->url($path, 'api_url');
        $json = $body === null ? null : json_encode($body, JSON_UNESCAPED_SLASHES);

        $signedHeaders = [
            '(request-target)' => $method.' '.parse_url($url, PHP_URL_PATH),
            'host' => parse_url($url, PHP_URL_HOST),
            'v-c-date' => gmdate('D, d M Y H:i:s').' GMT',
            'v-c-merchant-id' => $credentials['merchant_id'],
        ];

        if ($json !== null) {
            $signedHeaders['digest'] = 'SHA-256='.base64_encode(hash('sha256', $json, true));
        }

        $signature = $this->signHeaders($signedHeaders, $credentials['shared_secret']);

        $request = $this->http()->withHeaders(Arr::except($signedHeaders, '(request-target)') + [
            'signature' => sprintf(
                'keyid="%s", algorithm="HmacSHA256", headers="%s", signature="%s"',
                $credentials['key_id'],
                implode(' ', array_keys($signedHeaders)),
                $signature,
            ),
        ]);

        // The body is sent exactly as the text the digest was made of.
        $response = $json === null
            ? $request->get($url)
            : $request->withBody($json, 'application/json')->post($url);

        return $response->throw()->json() ?? [];
    }

    /**
     * HMAC-SHA256 of the "name: value" header lines, with the Base64 decoded shared secret as key.
     */
    protected function signHeaders(array $headers, string $sharedSecret): string
    {
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = "{$name}: {$value}";
        }

        return base64_encode(hash_hmac('sha256', implode("\n", $lines), base64_decode($sharedSecret), true));
    }
}
