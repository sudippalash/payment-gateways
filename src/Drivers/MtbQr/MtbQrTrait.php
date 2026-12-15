<?php

namespace Sudip\PaymentGateway\Drivers\MtbQr;

trait MtbQrTrait
{
    /**
     * A call to MTB. The API key, userid and password are sent Base64 encoded.
     */
    protected function call(array $credentials, string $endpoint, array $payload): array
    {
        return $this->http()
            ->acceptJson()
            ->withHeaders(['MTB-API-Key' => base64_encode($credentials['api_key'])])
            ->post($this->url($endpoint), $payload + [
                'userid' => base64_encode($credentials['userid']),
                'password' => base64_encode($credentials['password']),
            ])->throw()->json() ?? [];
    }
}
