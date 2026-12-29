<?php

namespace App\Modules\Identity\Services;

use App\Modules\Identity\Contracts\CustomerMagicLinkDelivery;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Http;
use Throwable;

class UchatMagicLinkDelivery implements CustomerMagicLinkDelivery
{
    public function available(): bool
    {
        $url = config('byruhaa.customer_magic_links.webhook_url');
        $bearer = config('byruhaa.customer_magic_links.webhook_bearer_token');
        $secret = config('byruhaa.customer_magic_links.webhook_signing_secret');

        return is_string($url)
            && filter_var($url, FILTER_VALIDATE_URL) !== false
            && parse_url($url, PHP_URL_SCHEME) === 'https'
            && parse_url($url, PHP_URL_USER) === null
            && parse_url($url, PHP_URL_FRAGMENT) === null
            && is_string($bearer) && strlen($bearer) >= 32
            && is_string($secret) && strlen($secret) >= 32;
    }

    public function send(string $phone, #[\SensitiveParameter] string $url, CarbonInterface $expiresAt, string $reference): bool
    {
        if (! $this->available()) {
            return false;
        }

        $payload = json_encode([
            'schema_version' => 1,
            'delivery_id' => $reference,
            'event' => 'customer.magic_link.requested',
            'domain' => 'identity',
            'occurred_at' => now()->toJSON(),
            'customer_phone' => $phone,
            'data' => [
                'verification' => ['url' => $url, 'expires_at' => $expiresAt->toJSON()],
            ],
        ], JSON_THROW_ON_ERROR);

        try {
            // Dedicated private delivery path. Never send these credentials through the normal
            // webhook queue, reporting stream, audit payload or a redirect to another host.
            return Http::withToken((string) config('byruhaa.customer_magic_links.webhook_bearer_token'))
                ->withHeaders(['Signature' => hash_hmac('sha256', $payload, (string) config('byruhaa.customer_magic_links.webhook_signing_secret'))])
                ->withoutRedirecting()
                ->connectTimeout(3)
                ->timeout(5)
                ->withBody($payload, 'application/json')
                ->post((string) config('byruhaa.customer_magic_links.webhook_url'))
                ->successful();
        } catch (Throwable) {
            // Exception messages/responses can contain the login URL. Do not log them.
            return false;
        }
    }
}
