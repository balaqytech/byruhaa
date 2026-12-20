<?php

use App\Enums\EventStatus;
use App\Enums\PaymentRefundState;
use App\Enums\PaymentState;
use App\Models\WebhookDelivery;
use App\Modules\Events\Models\Booking;
use App\Modules\Events\Models\BookingFamilyMember;
use App\Modules\Events\Models\BookingInstallment;
use App\Modules\Events\Models\BookingPaymentSchedule;
use App\Modules\Events\Models\Event;
use App\Modules\Events\States\Booking\PendingReview;
use App\Modules\Events\States\Booking\Rejected;
use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Models\PaymentRefund;
use App\Modules\Identity\Models\Customer;
use App\Modules\Identity\Models\User;
use App\Modules\Store\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Spatie\Permission\Models\Permission;

const ADMIN_TEST_TOKEN = 'synthetic-admin-token-test-only-000000000';
const ADMIN_TEST_PATH = '/api/v1/integrations/admin';

beforeEach(function (): void {
    Http::preventStrayRequests();
    Queue::fake();
    config([
        'app.key' => 'base64:'.base64_encode(random_bytes(32)),
        'byruhaa.uchat.api_token' => 'customer-integration-test-token',
        'byruhaa.uchat.webhook_url' => 'https://n8n.example.test/receive',
        'byruhaa.uchat.webhook_bearer_token' => 'webhook-synthetic-bearer',
        'byruhaa.uchat.webhook_signing_secret' => 'webhook-synthetic-signing-key',
        'byruhaa.admin_integration.token' => ADMIN_TEST_TOKEN,
        'byruhaa.admin_integration.enabled' => true,
        'byruhaa.admin_integration.review_enabled' => true,
    ]);
});

function adminIntegrationEmployee(string ...$permissions): User
{
    $staff = User::factory()->create();
    $staff->syncRoles([]);
    foreach ($permissions as $permission) {
        $staff->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }
    config(['byruhaa.admin_integration.staff_user_id' => $staff->id]);

    return $staff;
}

test('admin adapter fails closed and never accepts customer integration credentials', function () {
    $staff = adminIntegrationEmployee('ViewAny:Booking');
    $this->getJson(ADMIN_TEST_PATH.'/bookings')->assertUnauthorized();
    $this->withToken('customer-integration-test-token')->getJson(ADMIN_TEST_PATH.'/bookings')->assertUnauthorized();
    config(['byruhaa.admin_integration.enabled' => false]);
    $this->withToken(ADMIN_TEST_TOKEN)->getJson(ADMIN_TEST_PATH.'/bookings')->assertServiceUnavailable();
    config(['byruhaa.admin_integration.enabled' => true, 'byruhaa.admin_integration.token' => config('byruhaa.uchat.api_token')]);
    $this->withToken('customer-integration-test-token')->getJson(ADMIN_TEST_PATH.'/bookings')->assertServiceUnavailable();
    config(['byruhaa.admin_integration.token' => ADMIN_TEST_TOKEN]);
    $staff->delete();
    $this->withToken(ADMIN_TEST_TOKEN)->getJson(ADMIN_TEST_PATH.'/bookings')->assertServiceUnavailable();
});

test('listing is filtered, paginated, minimized and respects current staff permissions', function () {
    $staff = adminIntegrationEmployee('ViewAny:Booking');
    $event = Event::factory()->create();
    $from = CarbonImmutable::parse('2026-12-19 20:00:00', 'UTC');
    $included = Booking::factory()->for($event)->create(['created_at' => $from]);
    Booking::factory()->for($event)->create(['created_at' => $from->subSecond()]);
    Booking::factory()->for($event)->create(['created_at' => $from->addDay()]);
    Booking::factory()->create(['created_at' => $from->addSecond()]);

    $this->withToken(ADMIN_TEST_TOKEN)
        ->getJson(ADMIN_TEST_PATH.'/bookings?event_id='.$event->id.'&state=pending_review&from=2026-12-20&to=2026-12-20&per_page=1')
        ->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('total', 1)
        ->assertJsonPath('data.0.reference', $included->reference)
        ->assertJsonMissingPath('data.0.customer_id')->assertJsonMissingPath('data.0.participants');
    $this->getJson(ADMIN_TEST_PATH.'/bookings?from=2026-12-20')->assertUnprocessable();
    $this->getJson(ADMIN_TEST_PATH.'/bookings?per_page=51')->assertUnprocessable();
    $this->getJson(ADMIN_TEST_PATH.'/customers')->assertForbidden();
    $staff->revokePermissionTo('ViewAny:Booking');
    $this->getJson(ADMIN_TEST_PATH.'/bookings')->assertForbidden();
});

test('approval reuses contract creation and repeat requests produce one outbound event', function () {
    $staff = adminIntegrationEmployee('Approve:Booking');
    $booking = Booking::factory()->create();
    $attendee = BookingFamilyMember::factory()->for($booking)->create();
    $url = ADMIN_TEST_PATH.'/bookings/'.$booking->reference.'/approve';
    $this->withToken(ADMIN_TEST_TOKEN);
    config(['byruhaa.admin_integration.review_enabled' => false]);
    $this->postJson($url)->assertForbidden();
    config(['byruhaa.admin_integration.review_enabled' => true]);
    $this->postJson($url)->assertOk()->assertJsonPath('data.status', 'approved');
    $this->postJson($url)->assertOk()->assertJsonPath('data.status', 'approved');
    expect($booking->refresh()->reviewed_by_user_id)->toBe($staff->id)
        ->and($attendee->contract()->count())->toBe(1)
        ->and($booking->webhookDeliveries()->where('event', 'booking.approved')->count())->toBe(1);
});

test('rejection requires a reason and records the existing event once with the true status', function () {
    $staff = adminIntegrationEmployee('Update:Booking');
    $booking = Booking::factory()->create();
    $url = ADMIN_TEST_PATH.'/bookings/'.$booking->reference.'/reject';
    $this->withToken(ADMIN_TEST_TOKEN)->postJson($url)->assertUnprocessable()->assertJsonValidationErrors('reason');
    $this->postJson($url, ['reason' => 'Synthetic reason'])->assertOk()->assertJsonPath('data.status', 'rejected');
    $this->postJson($url, ['reason' => 'Synthetic reason'])->assertOk();
    $this->postJson($url, ['reason' => 'Different reason'])->assertConflict();
    expect($booking->refresh()->reviewed_by_user_id)->toBe($staff->id)
        ->and($booking->review_notes)->toBe('Synthetic reason');
    $delivery = $booking->webhookDeliveries()->where('event', 'booking.cancelled')->sole();
    expect(data_get($delivery->payload, 'data.booking.status'))->toBe('rejected');
    $websiteBooking = Booking::factory()->create();
    $websiteBooking->state->transitionTo(Rejected::class);
    expect(WebhookDelivery::query()->where('event', 'booking.cancelled')->count())->toBe(2);
    config(['byruhaa.admin_integration.review_enabled' => false]);
    $unchangedWebsiteBooking = Booking::factory()->create();
    $unchangedWebsiteBooking->state->transitionTo(Rejected::class);
    expect(WebhookDelivery::query()->where('event', 'booking.cancelled')->count())->toBe(2);
});

test('administrative decisions cannot override a cancelled event or reject a payment in progress', function () {
    adminIntegrationEmployee('Approve:Booking', 'Update:Booking');
    $cancelled = Booking::factory()->for(Event::factory()->state(['status' => EventStatus::Cancelled]))->create();
    $pending = Booking::factory()->create();
    $schedule = BookingPaymentSchedule::factory()->for($pending)->create();
    $installment = BookingInstallment::factory()->for($schedule, 'paymentSchedule')->create();
    Payment::factory()->for($installment, 'bookingInstallment')->create();

    $this->withToken(ADMIN_TEST_TOKEN)->postJson(ADMIN_TEST_PATH.'/bookings/'.$cancelled->reference.'/approve')->assertConflict();
    $this->postJson(ADMIN_TEST_PATH.'/bookings/'.$pending->reference.'/reject', ['reason' => 'Pending funds'])->assertConflict();
    expect($pending->refresh()->state)->toBeInstanceOf(PendingReview::class)
        ->and($cancelled->refresh()->state)->toBeInstanceOf(PendingReview::class);
});

test('financial and customer lists expose only allowed summaries', function () {
    adminIntegrationEmployee('ViewAny:Payment', 'ViewAny:PaymentRefund', 'ViewAny:Order', 'ViewAny:Customer');
    $paid = Payment::factory()->create([
        'state' => PaymentState::Paid,
        'paid_at' => '2026-12-20 09:00:00',
        'amount_baisa' => 1300,
        'response_payload' => ['private' => 'omit'],
    ]);
    Payment::factory()->create();
    $refund = PaymentRefund::factory()->for($paid)->create([
        'state' => PaymentRefundState::Succeeded,
        'processed_at' => '2026-12-20 10:00:00',
    ]);
    $customer = Customer::factory()->create();
    $order = Order::factory()->create();

    $this->withToken(ADMIN_TEST_TOKEN)->getJson(ADMIN_TEST_PATH.'/payments')->assertUnprocessable();
    $this->getJson(ADMIN_TEST_PATH.'/payments?from=2026-12-20&to=2026-12-20')
        ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.amount_baisa', 1300)
        ->assertJsonMissingPath('data.0.response_payload');
    $this->getJson(ADMIN_TEST_PATH.'/refunds?from=2026-12-20&to=2026-12-20')
        ->assertOk()->assertJsonPath('data.0.reference', $refund->reference)->assertJsonMissingPath('data.0.reason');
    $this->getJson(ADMIN_TEST_PATH.'/store/orders')
        ->assertOk()->assertJsonPath('data.0.reference', $order->reference)->assertJsonMissingPath('data.0.payment_token');
    $this->getJson(ADMIN_TEST_PATH.'/customers')
        ->assertOk()->assertJsonPath('data.0.name', $customer->name)->assertJsonMissingPath('data.0.phone_number');
    $this->getJson(ADMIN_TEST_PATH.'/store/refunds?from=2026-12-20&to=2026-12-20')->assertForbidden();
});
