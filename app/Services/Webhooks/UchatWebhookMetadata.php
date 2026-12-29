<?php

namespace App\Services\Webhooks;

use App\Data\UchatIdentity;
use App\Modules\Identity\Models\Customer;
use App\Modules\Identity\Models\MinorProfile;
use App\Modules\Identity\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

class UchatWebhookMetadata
{
    /** @param array<string, mixed> $payload
     * @return array{domain: string, actor: array{type: string, name: string|null}, customer_phone: mixed}
     */
    public function for(array $payload, User|Customer|null $initiator): array
    {
        $event = (string) $payload['event'];
        $domain = match (true) {
            isset($payload['domain']) => (string) $payload['domain'],
            str_starts_with($event, 'store.') => 'coffee',
            str_starts_with($event, 'wallet.') || isset($payload['data']['wallet_top_up']) => 'wallet',
            str_starts_with($event, 'booking.'), str_starts_with($event, 'event.'), str_starts_with($event, 'interest.'),
            isset($payload['data']['booking']), $event === 'payment.paid' => 'events',
            str_starts_with($event, 'customer.'), str_starts_with($event, 'minor.') => 'identity',
            default => 'finance',
        };

        return [
            'domain' => $domain,
            'actor' => $this->actor($initiator),
            'customer_phone' => $payload['customer_phone'] ?? null,
        ];
    }

    /** @return array{type: string, name: string|null} */
    private function actor(User|Customer|null $initiator): array
    {
        $request = app(Request::class);
        $integrationStaff = $request->attributes->get('adminIntegrationStaff');
        if ($integrationStaff instanceof User) {
            return ['type' => 'assistant', 'name' => Str::limit($integrationStaff->name, 120, '')];
        }
        if ($request->attributes->get(UchatIdentity::class) instanceof UchatIdentity) {
            return ['type' => 'assistant', 'name' => 'UChat'];
        }

        $actor = $initiator ?? Auth::user();
        if ($actor instanceof User) {
            return [
                'type' => Auth::getDefaultDriver() === 'staff-mcp' ? 'assistant' : 'admin',
                'name' => Str::limit($actor->name, 120, ''),
            ];
        }
        if ($actor instanceof Customer) {
            return ['type' => 'customer', 'name' => Str::limit($actor->name, 120, '')];
        }
        if ($actor instanceof MinorProfile) {
            return ['type' => 'customer', 'name' => null];
        }

        return ['type' => 'system', 'name' => null];
    }
}
