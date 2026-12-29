<?php

use App\Modules\Identity\Actions\Fortify\ResetUserPassword;
use App\Modules\Identity\Models\Customer;
use App\Modules\Identity\Models\CustomerMagicLink;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    config([
        'app.url' => 'https://byruhaa.test',
        'byruhaa.customer_magic_links.enabled' => true,
        'byruhaa.customer_magic_links.webhook_url' => 'https://private-workflow.test/magic-link',
        'byruhaa.customer_magic_links.webhook_bearer_token' => str_repeat('b', 40),
        'byruhaa.customer_magic_links.webhook_signing_secret' => str_repeat('s', 40),
        'byruhaa.uchat.api_token' => 'test-integration-token',
        'byruhaa.uchat.webhook_url' => null,
        'byruhaa.uchat.webhook_signing_secret' => null,
        'byruhaa.uchat.webhook_bearer_token' => null,
    ]);
    Http::preventStrayRequests();
    config(['test.magic_link_delivery_status' => 202]);
    Http::fake(['https://private-workflow.test/magic-link' => fn () => Http::response([], (int) config('test.magic_link_delivery_status'))]);
});

function issuedMagicToken(): string
{
    /** @var ClientRequest $request */
    $request = Http::recorded()->last()[0];
    $url = $request->data()['data']['verification']['url'];

    return (string) parse_url($url, PHP_URL_FRAGMENT);
}

test('enabled customer login and registration present the passwordless option', function (): void {
    $this->get(route('login'))->assertOk()->assertSee(route('customer.magic-link.request'), false);
    $this->get(route('register'))->assertOk()->assertSee(route('customer.magic-link.request'), false);
    $this->get(route('customer.magic-link.request'))->assertOk()->assertSee('رقم واتساب');
});

test('website sends a signed private link to the normalized phone without creating any account', function (): void {
    $this->post(route('customer.magic-link.send'), ['phone_number' => '91234567', 'redirect' => 'https://outside.test'])
        ->assertRedirect(route('customer.magic-link.request'))->assertSessionHas('status');

    Http::assertSent(function (ClientRequest $request): bool {
        $payload = $request->data();

        return $request->url() === 'https://private-workflow.test/magic-link'
            && $request->hasHeader('Authorization', 'Bearer '.str_repeat('b', 40))
            && $request->hasHeader('Signature', hash_hmac('sha256', $request->body(), str_repeat('s', 40)))
            && $payload['event'] === 'customer.magic_link.requested'
            && $payload['customer_phone'] === '+96891234567'
            && str_starts_with($payload['data']['verification']['url'], 'https://byruhaa.test/customer/magic-link/confirm#');
    });
    $token = issuedMagicToken();
    expect(strlen($token))->toBe(64);
    $link = CustomerMagicLink::query()->sole();
    expect($link->token_hash)->toBe(hash('sha256', $token))
        ->and($link->getRawOriginal('phone_number'))->not->toBe('+96891234567')
        ->and($link->phone_number)->toBe('+96891234567')
        ->and($link->consumed_at)->toBeNull()
        ->and(Customer::query()->count())->toBe(0);
    $this->assertGuest('customer');
    expect(json_encode(DB::table('customer_magic_links')->first()))->not->toContain($token);
});

test('scanner GET does not consume and new signup requires explicit consent and creates one verified customer without password', function (): void {
    $this->post(route('customer.magic-link.send'), ['phone_number' => '91234567'])->assertRedirect();
    $token = issuedMagicToken();

    $this->get(route('customer.magic-link.confirm'))->assertOk()->assertHeader('Referrer-Policy', 'no-referrer')->assertDontSee($token, false);
    $this->get(route('customer.magic-link.confirm'))->assertOk();
    expect(CustomerMagicLink::query()->sole()->consumed_at)->toBeNull();

    $this->post(route('customer.magic-link.redeem'), ['credential' => $token])
        ->assertOk()->assertSee('اسم ولي الأمر')->assertSee($token, false)->assertHeader('Referrer-Policy', 'no-referrer');
    $this->assertGuest('customer');
    expect(Customer::query()->count())->toBe(0);

    $this->post(route('customer.magic-link.redeem'), ['credential' => $token, 'register' => true, 'name' => 'ولي أمر تجريبي'])
        ->assertOk()->assertSee('يجب الموافقة على الشروط');
    expect(Customer::query()->count())->toBe(0);

    $this->post(route('customer.magic-link.redeem'), ['credential' => $token, 'register' => true, 'name' => 'ولي أمر تجريبي', 'consent_accepted' => true, 'redirect' => 'https://outside.test'])
        ->assertRedirect(route('customer.dashboard'));
    $customer = Customer::query()->sole();
    expect($customer->phone_number)->toBe('+96891234567')
        ->and($customer->hasVerifiedPhone())->toBeTrue()
        ->and($customer->passwordless_only)->toBeTrue()
        ->and($customer->passwordless_consented_at)->not->toBeNull()
        ->and($customer->civil_id)->toBeNull()
        ->and($customer->password)->not->toBe($token)
        ->and(CustomerMagicLink::query()->sole()->consumed_at)->not->toBeNull();
    $this->assertAuthenticatedAs($customer, 'customer');
    $this->assertGuest('web');
    $this->assertGuest('minor-profile');

    auth('customer')->logout();
    $this->post(route('customer.magic-link.redeem'), ['credential' => $token])
        ->assertUnprocessable()->assertDontSee($token, false);
    expect(Customer::query()->count())->toBe(1);
});

test('verified existing customer can log in by link and their own data is not overwritten', function (): void {
    $customer = Customer::factory()->create(['phone_number' => '+96891234567', 'phone_verified_at' => now(), 'name' => 'Original']);
    $this->withSession(['url.intended' => 'https://outside.test', 'store_cart_token' => 'old-cart']);
    $this->post(route('customer.magic-link.send'), ['phone_number' => '91234567'])->assertRedirect();
    $this->post(route('customer.magic-link.redeem'), ['credential' => issuedMagicToken(), 'name' => 'Replacement', 'register' => true, 'consent_accepted' => true])
        ->assertRedirect(route('customer.dashboard'))->assertSessionMissing('url.intended')->assertSessionMissing('store_cart_token');
    $this->assertAuthenticatedAs($customer, 'customer');
    expect($customer->refresh()->name)->toBe('Original')->and($customer->passwordless_only)->toBeFalse();
});

test('unverified legacy account cannot be taken over and can verify only from its existing authenticated session', function (): void {
    $legacy = Customer::factory()->create(['phone_number' => '+96891234567', 'phone_verified_at' => null]);
    $this->post(route('customer.magic-link.send'), ['phone_number' => '91234567'])->assertRedirect();
    $token = issuedMagicToken();
    $this->post(route('customer.magic-link.redeem'), ['credential' => $token])->assertUnprocessable()->assertSee('كلمة المرور الحالية مرة واحدة');
    $this->assertGuest('customer');
    expect($legacy->refresh()->hasVerifiedPhone())->toBeFalse();

    $this->actingAs(Customer::factory()->create(), 'customer')
        ->post(route('customer.magic-link.redeem'), ['credential' => $token])->assertUnprocessable();
    expect($legacy->refresh()->hasVerifiedPhone())->toBeFalse();
    $this->actingAs($legacy, 'customer')
        ->post(route('customer.magic-link.redeem'), ['credential' => $token])->assertRedirect(route('customer.dashboard'));
    expect($legacy->refresh()->hasVerifiedPhone())->toBeTrue();
});

test('invalid and expired links do not authenticate nor flash credentials', function (): void {
    $this->post(route('customer.magic-link.send'), ['phone_number' => '91234567'])->assertRedirect();
    $token = issuedMagicToken();
    $this->post(route('customer.magic-link.redeem'), ['credential' => str_repeat('0', 64)])->assertUnprocessable()->assertSessionMissing('_old_input.credential');
    $this->travel(11)->minutes();
    $this->post(route('customer.magic-link.redeem'), ['credential' => $token, 'register' => true, 'name' => 'Example', 'consent_accepted' => true])
        ->assertUnprocessable()->assertDontSee($token, false);
    expect(Customer::query()->count())->toBe(0);
    $this->assertGuest('customer');
});

test('a guest link cannot log in to an independently created matching account', function (): void {
    $this->post(route('customer.magic-link.send'), ['phone_number' => '91234567'])->assertRedirect();
    $token = issuedMagicToken();
    $customer = Customer::factory()->create(['phone_number' => '+96891234567', 'phone_verified_at' => now()]);
    $this->post(route('customer.magic-link.redeem'), ['credential' => $token])->assertUnprocessable();
    $this->assertGuest('customer');
    expect(Customer::query()->count())->toBe(1);
});

test('links issued to deleted or reassigned customer identities cannot be used', function (): void {
    $customer = Customer::factory()->create(['phone_number' => '+96891234567', 'phone_verified_at' => now()]);
    $this->post(route('customer.magic-link.send'), ['phone_number' => '91234567'])->assertRedirect();
    $token = issuedMagicToken();
    $customer->update(['phone_number' => '+96892345678']);
    Customer::factory()->create(['phone_number' => '+96891234567', 'phone_verified_at' => now()]);
    $this->post(route('customer.magic-link.redeem'), ['credential' => $token])->assertUnprocessable();
    $customer->delete();
    expect(CustomerMagicLink::query()->count())->toBe(0);
    $this->post(route('customer.magic-link.redeem'), ['credential' => $token])->assertUnprocessable();
    $this->assertGuest('customer');
});

test('UChat requests the link without learning the link or creating or verifying an account', function (): void {
    $response = $this->withToken('test-integration-token')->withHeader('X-WhatsApp-Phone', '91234567')
        ->postJson('/api/v1/integrations/uchat/account/magic-link', ['name' => 'ولي أمر مسجل في الدردشة'])
        ->assertAccepted()->assertExactJson(['data' => ['status' => 'accepted']]);
    $token = issuedMagicToken();
    $response->assertDontSee($token, false);
    expect(Customer::query()->count())->toBe(0);

    $this->post(route('customer.magic-link.redeem'), ['credential' => $token])
        ->assertOk()->assertSee('ولي أمر مسجل في الدردشة');
});

test('UChat cannot request for alternate body identity and must authenticate the integration', function (): void {
    $this->withHeader('X-WhatsApp-Phone', '91234567')->postJson('/api/v1/integrations/uchat/account/magic-link')->assertUnauthorized();
    $this->withToken('test-integration-token')->withHeader('X-WhatsApp-Phone', '91234567')
        ->postJson('/api/v1/integrations/uchat/account/magic-link', ['phone_number' => '92234567', 'customer_id' => 1])->assertUnprocessable();
    Http::assertNothingSent();
});

test('the same normalized number is throttled across website and integration', function (): void {
    $this->post(route('customer.magic-link.send'), ['phone_number' => '91234567'])->assertRedirect();
    $this->withToken('test-integration-token')->withHeader('X-WhatsApp-Phone', '+96891234567')
        ->postJson('/api/v1/integrations/uchat/account/magic-link')->assertStatus(429);
    Http::assertSentCount(1);
});

test('failed delivery invalidates the credential and feature defaults or incomplete settings refuse operations', function (): void {
    config(['test.magic_link_delivery_status' => 503]);
    $this->post(route('customer.magic-link.send'), ['phone_number' => '91234567'])->assertSessionHasErrors('phone_number');
    $token = issuedMagicToken();
    expect(CustomerMagicLink::query()->sole()->consumed_at)->not->toBeNull();
    $this->post(route('customer.magic-link.redeem'), ['credential' => $token])->assertUnprocessable();
    config(['byruhaa.customer_magic_links.enabled' => false]);
    $this->get(route('customer.magic-link.request'))->assertNotFound();
    $this->withToken('test-integration-token')->withHeader('X-WhatsApp-Phone', '92345678')
        ->postJson('/api/v1/integrations/uchat/account/magic-link')->assertStatus(503);
    expect(CustomerMagicLink::query()->count())->toBe(1);
});

test('passwordless-only account cannot be taken over via password login or reset or unverified phone change', function (): void {
    $this->post(route('customer.magic-link.send'), ['phone_number' => '91234567'])->assertRedirect();
    $token = issuedMagicToken();
    $this->post(route('customer.magic-link.redeem'), ['credential' => $token, 'register' => true, 'name' => 'Example', 'consent_accepted' => true])->assertRedirect();
    $customer = Customer::query()->sole();
    auth('customer')->logout();

    $customer->forceFill(['password' => 'password', 'email' => 'test@example.invalid'])->save();
    $this->post(route('login.store'), ['login' => '91234567', 'password' => 'password'])->assertSessionHasErrors('login');
    $this->assertGuest('customer');
    Notification::fake();
    $customer->sendPasswordResetNotification('test-reset-token');
    Notification::assertNothingSent();
    expect(fn () => app(ResetUserPassword::class)->reset($customer, ['password' => 'Password1', 'password_confirmation' => 'Password1']))->toThrow(ValidationException::class);
    expect(fn () => $customer->update(['phone_number' => '+96892345678']))->toThrow(ValidationException::class);
    expect($customer->refresh()->phone_number)->toBe('+96891234567');
});
