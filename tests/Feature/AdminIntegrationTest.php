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
use App\Modules\Identity\Models\FamilyMember;
use App\Modules\Identity\Models\User;
use App\Modules\Store\Models\Order;
use App\Services\Webhooks\ByruhaaWebhookSender;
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
        ->assertJsonPath('data.0.customer_id', $included->customer_id)
        ->assertJsonPath('data.0.participants', [])->assertJsonPath('data.0.payment_status', 'not_required')
        ->assertJsonMissingPath('data.0.customer_phone');
    $this->getJson(ADMIN_TEST_PATH.'/bookings?from=2026-12-20')->assertUnprocessable();
    $this->getJson(ADMIN_TEST_PATH.'/bookings?per_page=51')->assertUnprocessable();
    $this->getJson(ADMIN_TEST_PATH.'/customers')->assertForbidden();
    $staff->revokePermissionTo('ViewAny:Booking');
    $this->getJson(ADMIN_TEST_PATH.'/bookings')->assertForbidden();
});

test('private booking details include the recorded participant profile and review without extra personal fields', function () {
    $staff = adminIntegrationEmployee('ViewAny:Booking', 'Approve:Booking');
    $customer = Customer::factory()->create(['name' => 'Synthetic guardian']);
    $event = Event::factory()->create(['name' => 'Synthetic program']);
    $booking = Booking::factory()->for($event)->for($customer)->create([
        'total_baisa' => 10000,
        'created_at' => '2026-12-19 21:00:00',
    ]);
    Booking::factory()->for($event)->create();
    $member = FamilyMember::factory()->for($customer)->create([
        'name' => 'Synthetic attendee', 'birth_date' => '2016-12-20', 'grade' => 'Grade 4',
        'medical_notes' => 'Private note', 'school_name' => 'Private school',
    ]);
    BookingFamilyMember::factory()->for($booking)->for($member)->create();

    $url = ADMIN_TEST_PATH.'/bookings?per_page=1&reference='.$booking->reference;
    $this->withToken(ADMIN_TEST_TOKEN)->getJson($url)
        ->assertOk()->assertJsonPath('total', 1)
        ->assertJsonPath('data.0.event_title', $event->name)
        ->assertJsonPath('data.0.customer_id', $customer->id)
        ->assertJsonPath('data.0.customer_name', $customer->name)
        ->assertJsonPath('data.0.participants', [['name' => 'Synthetic attendee', 'age' => 10, 'grade' => 'Grade 4']])
        ->assertJsonPath('data.0.amount_baisa', 10000)
        ->assertJsonPath('data.0.payment_status', 'unpaid')
        ->assertJsonPath('data.0.reviewed_at', null)
        ->assertJsonPath('data.0.reviewer_name', null)
        ->assertJsonMissingPath('data.0.review_notes');
    $this->postJson(ADMIN_TEST_PATH.'/bookings/'.$booking->reference.'/approve')->assertOk();
    $booking->refresh();
    $this->getJson($url)->assertOk()
        ->assertJsonPath('data.0.state', 'approved')
        ->assertJsonPath('data.0.reviewer_name', $staff->name)
        ->assertJsonPath('data.0.reviewed_at', $booking->reviewed_at->toIso8601String())
        ->assertJsonPath('data.0.updated_at', $booking->updated_at->toIso8601String());
    $this->getJson(ADMIN_TEST_PATH.'/bookings?reference=not-this-booking')->assertOk()->assertJsonPath('data', []);
});

test('booking payment summary separates actual collections from attempts and pending refunds', function () {
    adminIntegrationEmployee('ViewAny:Booking');
    $booking = Booking::factory()->create(['total_baisa' => 10000]);
    $schedule = BookingPaymentSchedule::factory()->for($booking)->create();
    $first = BookingInstallment::factory()->for($schedule, 'paymentSchedule')->create(['sequence' => 1]);
    $second = BookingInstallment::factory()->for($schedule, 'paymentSchedule')->create(['sequence' => 2]);
    $payment = Payment::factory()->for($first, 'bookingInstallment')->create(['state' => PaymentState::Paid, 'amount_baisa' => 4000]);
    $last = Payment::factory()->for($second, 'bookingInstallment')->create(['state' => PaymentState::Pending, 'amount_baisa' => 6000]);
    Payment::factory()->for($second, 'bookingInstallment')->create(['state' => PaymentState::Failed, 'amount_baisa' => 6000]);
    Payment::factory()->create(['state' => PaymentState::Paid, 'amount_baisa' => 9000]);
    $refund = PaymentRefund::factory()->for($payment)->create(['state' => PaymentRefundState::Pending, 'amount_baisa' => 1000]);
    $url = ADMIN_TEST_PATH.'/bookings?reference='.$booking->reference;

    $this->withToken(ADMIN_TEST_TOKEN)->getJson($url)->assertOk()
        ->assertJsonPath('data.0.paid_baisa', 4000)->assertJsonPath('data.0.payment_status', 'partially_paid');
    $last->update(['state' => PaymentState::Paid]);
    $this->getJson($url)->assertOk()
        ->assertJsonPath('data.0.paid_baisa', 10000)->assertJsonPath('data.0.payment_status', 'paid');
    $refund->update(['state' => PaymentRefundState::Succeeded]);
    $payment->update(['state' => PaymentState::PartiallyRefunded]);
    $this->getJson($url)->assertOk()
        ->assertJsonPath('data.0.paid_baisa', 9000)->assertJsonPath('data.0.payment_status', 'partially_paid');

    $payment->update(['state' => PaymentState::Refunded]);
    $last->update(['state' => PaymentState::Refunded]);
    $this->getJson($url)->assertOk()
        ->assertJsonPath('data.0.paid_baisa', 0)->assertJsonPath('data.0.payment_status', 'refunded');
});

test('shared booking notifications add only an opt-in summary', function () {
    $booking = Booking::factory()->create(['total_baisa' => 10000]);
    $member = FamilyMember::factory()->for($booking->customer)->create(['grade' => 'Private grade']);
    BookingFamilyMember::factory()->for($booking)->for($member)->create();
    app(ByruhaaWebhookSender::class)->sendBookingCreated($booking);
    $legacy = $booking->webhookDeliveries()->where('event', 'booking.created')->sole()->payload;

    config(['byruhaa.admin_integration.outbound_events_enabled' => true]);
    adminIntegrationEmployee('Approve:Booking');
    $this->withToken(ADMIN_TEST_TOKEN)->postJson(ADMIN_TEST_PATH.'/bookings/'.$booking->reference.'/approve')->assertOk();
    $updated = $booking->webhookDeliveries()->where('event', 'booking.approved')->sole()->payload;
    expect(data_get($legacy, 'data.booking'))->not->toHaveKeys(['paid_baisa', 'participant_count'])
        ->and(data_get($updated, 'data.booking'))->toMatchArray([
            'reference' => $booking->reference, 'status' => 'approved', 'participant_count' => 1, 'amount_baisa' => 10000,
            'paid_baisa' => 0, 'payment_status' => 'unpaid', 'currency' => 'OMR',
        ])
        ->not->toHaveKey('reviewer_name')
        ->and(data_get($updated, 'data.participants.0'))->not->toHaveKeys(['age', 'grade', 'birth_date']);
    expect(data_get($updated, 'data.booking.reviewed_at'))->not->toBeNull();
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
    $staff = adminIntegrationEmployee('Update:Booking', 'ViewAny:Booking');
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
    $this->getJson(ADMIN_TEST_PATH.'/bookings?reference='.$booking->reference)->assertOk()
        ->assertJsonPath('data.0.state', 'rejected')
        ->assertJsonPath('data.0.reviewed_at', $booking->reviewed_at->toIso8601String())
        ->assertJsonPath('data.0.reviewer_name', $staff->name)
        ->assertJsonMissingPath('data.0.review_notes');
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

test('administrative customer search matches a name substring and treats wildcards literally', function (): void {
    adminIntegrationEmployee('ViewAny:Customer');
    $matched = Customer::factory()->create(['name' => 'أحمد سعيد']);
    $literal = Customer::factory()->create(['name' => 'Synthetic %_ record']);
    Customer::factory()->create(['name' => 'SyntheticXXrecord']);

    $this->withToken(ADMIN_TEST_TOKEN)->getJson(ADMIN_TEST_PATH.'/customers?search='.rawurlencode('أحمد'))
        ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $matched->id)
        ->assertJsonMissingPath('data.0.phone_number')->assertJsonMissingPath('data.0.email');
    $this->getJson(ADMIN_TEST_PATH.'/customers?search='.rawurlencode('%_'))
        ->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.id', $literal->id);
    $this->getJson(ADMIN_TEST_PATH.'/customers?search=x')->assertUnprocessable();
});

test('customer detail is separately authorized and returns only owned, paginated and minimized records', function (): void {
    $staff = adminIntegrationEmployee('ViewAny:Customer');
    $customer = Customer::factory()->create(['name' => 'Synthetic guardian', 'email' => 'private@example.test']);
    $other = Customer::factory()->create();
    $first = FamilyMember::factory()->for($customer)->create();
    $second = FamilyMember::factory()->for($customer)->create();
    FamilyMember::factory()->for($other)->create();
    $booking = Booking::factory()->for($customer)->create();
    Booking::factory()->for($other)->create();
    $order = Order::factory()->create(['customer_id' => $customer->id, 'customer_email' => 'order-contact@example.test']);
    Order::factory()->create(['customer_id' => $other->id]);
    $url = ADMIN_TEST_PATH.'/customers/'.$customer->id;

    $this->getJson($url)->assertUnauthorized();
    $this->withToken(ADMIN_TEST_TOKEN)->getJson($url)->assertForbidden();
    $staff->givePermissionTo(Permission::findOrCreate('View:Customer', 'web'));

    $this->getJson($url.'?per_page=1')
        ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
        ->assertJsonPath('data.id', $customer->id)
        ->assertJsonPath('data.family_members.total', 2)
        ->assertJsonPath('data.family_members.data.0.id', $first->id)
        ->assertJsonMissingPath('data.bookings')->assertJsonMissingPath('data.orders')
        ->assertJsonMissingPath('data.phone_number')->assertJsonMissingPath('data.email')
        ->assertJsonMissingPath('data.family_members.data.0.birth_date')
        ->assertJsonMissingPath('data.family_members.data.0.medical_notes');

    $staff->givePermissionTo(Permission::findOrCreate('ViewAny:Booking', 'web'), Permission::findOrCreate('ViewAny:Order', 'web'));
    $this->getJson($url.'?per_page=1&family_members_page=2')
        ->assertOk()->assertJsonPath('data.family_members.data.0.id', $second->id)
        ->assertJsonPath('data.bookings.total', 1)->assertJsonPath('data.bookings.data.0.reference', $booking->reference)
        ->assertJsonPath('data.bookings.data.0.event_title', $booking->event->name)
        ->assertJsonPath('data.orders.total', 1)->assertJsonPath('data.orders.data.0.reference', $order->reference)
        ->assertJsonMissingPath('data.orders.data.0.customer_phone')
        ->assertJsonMissingPath('data.orders.data.0.customer_email')
        ->assertJsonMissingPath('data.orders.data.0.payment_token');

    $this->getJson($url.'?bookings_page=0')->assertUnprocessable();
    $this->getJson(ADMIN_TEST_PATH.'/customers/999999999')->assertNotFound();
});
