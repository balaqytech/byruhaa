<?php

namespace App\Modules\Identity\Services;

use App\Modules\Identity\Actions\CreateCustomerAccount;
use App\Modules\Identity\Contracts\CustomerMagicLinkDelivery;
use App\Modules\Identity\Models\Customer;
use App\Modules\Identity\Models\CustomerMagicLink;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class CustomerMagicLinks
{
    public function __construct(private CustomerMagicLinkDelivery $delivery, private CreateCustomerAccount $accounts) {}

    public function available(): bool
    {
        $origin = config('app.url');

        return config('byruhaa.customer_magic_links.enabled')
            && is_string($origin) && filter_var($origin, FILTER_VALIDATE_URL) !== false
            && parse_url($origin, PHP_URL_USER) === null && parse_url($origin, PHP_URL_QUERY) === null && parse_url($origin, PHP_URL_FRAGMENT) === null
            && (parse_url($origin, PHP_URL_SCHEME) === 'https'
                || (app()->environment('local', 'testing') && parse_url($origin, PHP_URL_SCHEME) === 'http'))
            && $this->delivery->available();
    }

    /** @return 'accepted'|'unavailable'|'rate_limited' */
    public function issue(string $phone, ?string $name, string $ip, bool $integration = false): string
    {
        if (! $this->available() || ! preg_match('/\A\+[1-9]\d{6,14}\z/D', $phone)) {
            return 'unavailable';
        }

        // Do this only after identity/phone validation and integration authorization.
        // Named route middleware can run before custom auth middleware and consume a victim's quota.
        $fingerprint = hash('sha256', $phone);
        $limits = [
            ['magic-phone-minute:'.$fingerprint, 1, 60],
            ['magic-phone-hour:'.$fingerprint, 5, 3600],
            ['magic-ip:'.hash('sha256', ($integration ? 'api|' : 'web|').$ip), $integration ? 300 : 20, 3600],
        ];
        $lock = Cache::lock('magic-link-send:'.$fingerprint, 15);
        if (! $lock->get()) {
            return 'rate_limited';
        }

        try {
            foreach ($limits as [$key, $maximum, $decay]) {
                if (RateLimiter::tooManyAttempts($key, $maximum)) {
                    return 'rate_limited';
                }
            }

            foreach ($limits as [$key, $maximum, $decay]) {
                RateLimiter::hit($key, $decay);
            }

            return $this->createAndSend($phone, $name) ? 'accepted' : 'unavailable';
        } finally {
            $lock->release();
        }
    }

    private function createAndSend(string $phone, ?string $name): bool
    {
        $token = bin2hex(random_bytes(32));
        $link = CustomerMagicLink::create([
            'customer_id' => Customer::query()->where('phone_number', $phone)->value('id'),
            'reference' => (string) Str::uuid(),
            'token_hash' => hash('sha256', $token),
            'phone_number' => $phone,
            'requested_name' => $name,
            'expires_at' => now()->addMinutes(10),
        ]);

        // The fragment never enters HTTP access logs or Referer headers. Use canonical APP_URL,
        // never the incoming Host, and do not return the link to any API caller.
        $url = rtrim((string) config('app.url'), '/').route('customer.magic-link.confirm', absolute: false).'#'.$token;

        if (! $this->delivery->send($phone, $url, $link->expires_at, $link->reference)) {
            $link->forceFill(['consumed_at' => now()])->save();

            return false;
        }

        return true;
    }

    /**
     * @return array{state: 'invalid'|'registration_required'|'legacy_login_required'|'different_session'|'authenticated', customer?: Customer, suggested_name?: string|null}
     */
    public function redeem(#[\SensitiveParameter] string $token, ?Customer $sessionCustomer, ?string $name = null, bool $consent = false): array
    {
        if (! $this->available() || ! preg_match('/\A[a-f0-9]{64}\z/D', $token)) {
            return ['state' => 'invalid'];
        }

        try {
            return DB::transaction(function () use ($token, $sessionCustomer, $name, $consent): array {
                // Claim with a conditional write first, before any reads. This safely serializes
                // simultaneous redemptions even on SQLite, which does not support row locks.
                $hash = hash('sha256', $token);
                $claimed = CustomerMagicLink::query()->where('token_hash', $hash)
                    ->whereNull('consumed_at')->where('expires_at', '>', now())
                    ->update(['consumed_at' => now()]);
                if ($claimed !== 1) {
                    return ['state' => 'invalid'];
                }

                $link = CustomerMagicLink::query()->where('token_hash', $hash)->firstOrFail();
                $customer = Customer::query()->where('phone_number', $link->phone_number)->lockForUpdate()->first();
                // A link requested before account creation, phone reassignment or deletion
                // cannot authenticate a different account that appeared in the meantime.
                if ($link->customer_id !== $customer?->id) {
                    return ['state' => 'invalid'];
                }

                if ($sessionCustomer !== null && $customer?->id !== $sessionCustomer->id) {
                    $link->forceFill(['consumed_at' => null])->save();

                    return ['state' => 'different_session'];
                }

                if ($customer !== null && ! $customer->hasVerifiedPhone() && $sessionCustomer?->id !== $customer->id) {
                    // Legacy phone numbers were accepted without verification. Require the
                    // existing authenticated guardian before enabling passwordless login.
                    $link->forceFill(['consumed_at' => null])->save();

                    return ['state' => 'legacy_login_required'];
                }

                if ($customer === null && ($name === null || trim($name) === '' || mb_strlen($name) > 255 || ! $consent)) {
                    // The claim is released inside the transaction while the user is still
                    // completing signup; only a successful registration consumes the token.
                    $link->forceFill(['consumed_at' => null])->save();

                    return ['state' => 'registration_required', 'suggested_name' => $link->requested_name];
                }

                if ($customer === null) {
                    $customer = $this->accounts->createPasswordless($name, $link->phone_number);
                    $link->forceFill(['customer_id' => $customer->id])->save();
                } else {
                    $customer->forceFill(['phone_verified_at' => $customer->phone_verified_at ?? now()])->save();
                }

                return ['state' => 'authenticated', 'customer' => $customer];
            }, 3);
        } catch (UniqueConstraintViolationException) {
            // Concurrent verified signup or legacy account creation won the unique phone.
            // Reissue a link rather than logging into an account not bound to this token.
            return ['state' => 'invalid'];
        }
    }
}
