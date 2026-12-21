<?php

use App\Models\WebhookDelivery;
use App\Modules\Events\Models\Booking;
use App\Modules\Events\States\Booking\Rejected;
use App\Modules\Identity\Models\Customer;
use App\Modules\Identity\Models\User;
use App\Modules\Store\Models\Order;
use App\Services\Webhooks\ByruhaaWebhookSender;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Permission;

beforeEach(function (): void {
    Queue::fake();
    Http::preventStrayRequests();
    config([
        'app.key' => 'base64:'.base64_encode(random_bytes(32)),
        'byruhaa.uchat.webhook_url' => 'https://n8n.example.test/receive',
        'byruhaa.uchat.webhook_signing_secret' => 'test-only-signature',
        'byruhaa.uchat.webhook_bearer_token' => 'test-only-bearer',
    ]);
});

test('outbound metadata is opt-in and does not change existing deliveries', function (): void {
    $customer = Customer::factory()->create();
    app(ByruhaaWebhookSender::class)->sendCustomerRegistered($customer);

    $delivery = WebhookDelivery::query()->where('event', 'customer.registered')->sole();
    expect($delivery->payload)->not->toHaveKeys(['domain', 'actor']);
});

test('new administrative metadata identifies the staff member and retains existing booking type', function (): void {
    config(['byruhaa.admin_integration.outbound_events_enabled' => true]);
    $staff = User::factory()->create(['name' => 'Test staff']);
    $this->actingAs($staff, 'web');
    $booking = Booking::factory()->create();
    $booking->state->transitionTo(Rejected::class);

    $delivery = $booking->webhookDeliveries()->where('event', 'booking.cancelled')->sole();
    expect(data_get($delivery->payload, 'data.booking.status'))->toBe('rejected')
        ->and($delivery->payload['actor'])->toBe(['type' => 'admin', 'name' => 'Test staff'])
        ->and($delivery->payload['domain'])->toBe('events')
        ->and($delivery->payload['delivery_id'])->toBe($delivery->id);
});

test('admin api actor is server-derived and supplies no customer or token as actor', function (): void {
    $staff = User::factory()->create(['name' => 'WhatsApp service']);
    $staff->givePermissionTo(Permission::findOrCreate('Update:Booking', 'web'));
    $token = str_repeat('r', 40);
    config([
        'byruhaa.admin_integration.outbound_events_enabled' => true,
        'byruhaa.admin_integration.enabled' => true,
        'byruhaa.admin_integration.review_enabled' => true,
        'byruhaa.admin_integration.token' => $token,
        'byruhaa.admin_integration.staff_user_id' => $staff->id,
    ]);
    $booking = Booking::factory()->create();
    $this->withToken($token)->postJson('/api/v1/integrations/admin/bookings/'.$booking->reference.'/reject', [
        'reason' => 'Private internal reason',
        'actor' => ['type' => 'admin', 'name' => 'Untrusted input'],
        'domain' => 'coffee',
    ])->assertOk();
    $delivery = $booking->webhookDeliveries()->where('event', 'booking.cancelled')->sole();
    expect($delivery->payload['actor'])->toBe(['type' => 'assistant', 'name' => 'WhatsApp service'])
        ->and($delivery->payload['domain'])->toBe('events')
        ->and(data_get($delivery->payload, 'data.booking.reason'))->toBeNull();
});

test('existing store event is classified coffee without adding another order event', function (): void {
    config(['byruhaa.admin_integration.outbound_events_enabled' => true]);
    $order = Order::factory()->create();
    app(ByruhaaWebhookSender::class)->sendUchatOrderState($order);
    $delivery = $order->webhookDeliveries()->sole();
    expect($delivery->event)->toStartWith('store.order.')
        ->and($delivery->payload['domain'])->toBe('coffee')
        ->and($delivery->payload['actor'])->toBe(['type' => 'system', 'name' => null]);
});

test('customer registration labels the actual customer on the website without relying on login', function (): void {
    config(['byruhaa.admin_integration.outbound_events_enabled' => true]);
    $customer = Customer::factory()->create(['name' => 'Synthetic customer']);
    app(ByruhaaWebhookSender::class)->sendCustomerRegistered($customer);

    $delivery = WebhookDelivery::query()->where('event', 'customer.registered')->sole();
    expect($delivery->payload['actor'])->toBe(['type' => 'customer', 'name' => 'Synthetic customer'])
        ->and($delivery->payload['domain'])->toBe('identity');
});
