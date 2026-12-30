<?php

namespace App\Modules\Identity\Infrastructure\Messaging;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\ServiceUnavailableHttpException;

class WhatsAppOtpSender
{
    public function isConfigured(): bool
    {
        foreach (['api_version', 'phone_number_id', 'access_token', 'template_name', 'template_language'] as $key) {
            if (blank(config('services.whatsapp.'.$key))) {
                return false;
            }
        }

        return true;
    }

    public function send(string $phone, string $code): void
    {
        if (! $this->isConfigured()) {
            throw new ServiceUnavailableHttpException(null, 'WhatsApp delivery is not configured.');
        }

        $version = config('services.whatsapp.api_version');
        $phoneNumberId = config('services.whatsapp.phone_number_id');
        $parameters = [['type' => 'text', 'text' => $code]];

        try {
            $response = Http::withToken(config('services.whatsapp.access_token'))
                ->acceptJson()
                ->asJson()
                ->connectTimeout(5)
                ->timeout(15)
                ->post("https://graph.facebook.com/{$version}/{$phoneNumberId}/messages", [
                    'messaging_product' => 'whatsapp',
                    'recipient_type' => 'individual',
                    'to' => ltrim($phone, '+'),
                    'type' => 'template',
                    'template' => [
                        'name' => config('services.whatsapp.template_name'),
                        'language' => ['code' => config('services.whatsapp.template_language')],
                        'components' => [
                            ['type' => 'body', 'parameters' => $parameters],
                            [
                                'type' => 'button',
                                'sub_type' => 'url',
                                'index' => '0',
                                'parameters' => $parameters,
                            ],
                        ],
                    ],
                ]);
        } catch (ConnectionException) {
            // Do not log the request or exception: they can contain the token and OTP.
            Log::warning('WhatsApp OTP request failed to connect.');

            throw new ServiceUnavailableHttpException(null, 'WhatsApp delivery is temporarily unavailable.');
        }

        if (! $response->successful() || ! is_string($response->json('messages.0.id')) || $response->json('messages.0.id') === '') {
            Log::warning('WhatsApp OTP request was not accepted.', [
                'http_status' => $response->status(),
                'error_code' => $response->json('error.code'),
                'error_subcode' => $response->json('error.error_subcode'),
            ]);

            throw new ServiceUnavailableHttpException(null, 'WhatsApp delivery is temporarily unavailable.');
        }
    }
}
