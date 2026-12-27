<?php

namespace Sudip\PaymentGateway\Drivers\MtbQr;

trait MtbQrTrait
{
    /**
     * A request to MTB. The API key, userid and password are sent Base64 encoded.
     */
    protected function sendRequest(array $credentials, string $endpoint, array $payload): array
    {
        $payload += [
            'userid' => base64_encode($credentials['userid']),
            'password' => base64_encode($credentials['password']),
        ];

        return $this->http()
            ->acceptJson()
            ->withHeaders(['MTB-API-Key' => base64_encode($credentials['api_key'])])
            ->post($this->url($endpoint), $payload)
            ->throw()
            ->json() ?? [];
    }
}
