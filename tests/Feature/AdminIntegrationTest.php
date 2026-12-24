<?php

use App\Enums\BookingInstallmentState;
use App\Enums\EventStatus;
use App\Enums\PaymentRefundState;
use App\Enums\PaymentState;
use App\Enums\SeatAllocationState;
use App\Filament\Resources\Bookings\Pages\ListBookings;
use App\Models\WebhookDelivery;
use App\Modules\Events\Actions\ReserveBookingSeats;
use App\Modules\Events\Models\Booking;
use App\Modules\Events\Models\BookingFamilyMember;
use App\Modules\Events\Models\BookingInstallment;
use App\Modules\Events\Models\BookingPaymentSchedule;
use App\Modules\Events\Models\BookingSeatAllocation;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventContract;
use App\Modules\Events\States\Booking\Approved;
use App\Modules\Events\States\Booking\Cancelled;
use App\Modules\Events\States\Booking\PendingReview;
use App\Modules\Events\States\Booking\Rejected;
use App\Modules\Events\States\Contract\Voided;
use App\Modules\Finance\Actions\ConfirmThawaniPayment;
use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Models\PaymentRefund;
use App\Modules\Identity\Models\Customer;
use App\Modules\Identity\Models\FamilyMember;
use App\Modules\Identity\Models\User;
use App\Modules\Store\Models\Order;
use App\Services\Webhooks\ByruhaaWebhookSender;
use Carbon\CarbonImmutable;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpKernel\Exception\HttpException;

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

test('administrative payments resolve booking references without rewriting financial records', function (): void {
    $staff = adminIntegrationEmployee('ViewAny:Payment');
    $booking = Booking::factory()->create();
    $schedule = BookingPaymentSchedule::factory()->for($booking)->create();
    $first = BookingInstallment::factory()->for($schedule, 'paymentSchedule')->create(['sequence' => 1]);
    $second = BookingInstallment::factory()->for($schedule, 'paymentSchedule')->create(['sequence' => 2]);

    $legacy = Payment::factory()->for($first, 'bookingInstallment')->create([
        'state' => PaymentState::Paid,
        'paid_at' => '2026-12-20 09:00:00',
        'subject_type' => null,
        'subject_reference' => null,
    ]);
    $new = Payment::factory()->for($second, 'bookingInstallment')->create([
        'state' => PaymentState::Paid,
        'paid_at' => '2026-12-20 10:00:00',
    ]);
    $other = Payment::factory()->create([
        'booking_installment_id' => null,
        'subject_type' => 'store_order',
        'subject_reference' => 'STORE-EXAMPLE',
        'state' => PaymentState::Paid,
        'paid_at' => '2026-12-20 11:00:00',
    ]);
    Payment::factory()->create(['state' => PaymentState::Pending]);
    Payment::factory()->create(['state' => PaymentState::Paid, 'paid_at' => '2026-12-21 09:00:00']);

    $url = ADMIN_TEST_PATH.'/payments?from=2026-12-20&to=2026-12-20&per_page=2';
    $this->withToken(ADMIN_TEST_TOKEN)->getJson($url)
        ->assertOk()->assertJsonPath('total', 3)
        ->assertJsonPath('data.0.reference', $other->reference)
        ->assertJsonPath('data.0.subject_type', 'store_order')
        ->assertJsonPath('data.0.subject_reference', 'STORE-EXAMPLE')
        ->assertJsonPath('data.1.reference', $new->reference)
        ->assertJsonPath('data.1.subject_type', 'booking')
        ->assertJsonPath('data.1.subject_reference', $booking->reference)
        ->assertJsonMissingPath('data.1.booking_installment')
        ->assertJsonMissingPath('data.1.booking_installment_id');
    $this->getJson($url.'&page=2')->assertOk()
        ->assertJsonPath('data.0.reference', $legacy->reference)
        ->assertJsonPath('data.0.subject_type', 'booking')
        ->assertJsonPath('data.0.subject_reference', $booking->reference)
        ->assertJsonPath('data.0.amount_baisa', $legacy->amount_baisa)
        ->assertJsonPath('data.0.currency', $legacy->currency)
        ->assertJsonPath('data.0.state', 'paid');

    expect($legacy->refresh()->subject_reference)->toBeNull()
        ->and($legacy->subject_type)->toBeNull();
    $staff->revokePermissionTo('ViewAny:Payment');
    $this->getJson($url)->assertForbidden();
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

test('approved booking cancellation retains signed evidence and refers only collected funds to Finance', function (int $paidBaisa) {
    $staff = adminIntegrationEmployee('Cancel:Booking', 'ViewAny:Booking');
    config([
        'byruhaa.admin_integration.cancel_enabled' => true,
        'byruhaa.admin_integration.outbound_events_enabled' => true,
    ]);
    Http::fake([]);
    Storage::fake('local');
    $booking = Booking::factory()->create(['state' => Approved::$name, 'total_baisa' => 10000]);
    $participant = BookingFamilyMember::factory()->for($booking)->create();
    $previous = EventContract::factory()->for($participant, 'bookingFamilyMember')->create(['state' => Voided::$name, 'superseded_at' => now()->subDay()]);
    $contract = EventContract::factory()->for($participant, 'bookingFamilyMember')->create();
    $contract->sign('data:image/png;base64,'.base64_encode('original signature'), 'Original signer');
    $signedAt = $contract->signed_at;
    $signaturePath = $contract->signature_path;
    $html = $contract->contract_html;
    $secondParticipant = BookingFamilyMember::factory()->for($booking)->create();
    $unsigned = EventContract::factory()->for($secondParticipant, 'bookingFamilyMember')->create();
    $schedule = BookingPaymentSchedule::factory()->for($booking)->create(['total_baisa' => 10000]);
    $installment = BookingInstallment::factory()->for($schedule, 'paymentSchedule')->create([
        'sequence' => 1,
        'state' => $paidBaisa > 0 ? BookingInstallmentState::Paid : BookingInstallmentState::Pending,
        'amount_baisa' => $paidBaisa > 0 ? $paidBaisa : 10000,
    ]);
    $payment = $paidBaisa > 0 ? Payment::factory()->for($installment, 'bookingInstallment')->create([
        'state' => PaymentState::Paid, 'amount_baisa' => $paidBaisa, 'paid_at' => now(),
    ]) : null;
    $future = $paidBaisa < 10000 && $paidBaisa > 0
        ? BookingInstallment::factory()->for($schedule, 'paymentSchedule')->create(['sequence' => 2, 'amount_baisa' => 10000 - $paidBaisa])
        : null;
    $seat = BookingSeatAllocation::factory()->for($booking)->create(['state' => $paidBaisa > 0 ? SeatAllocationState::Reserved : SeatAllocationState::Held, 'seat_count' => 2]);
    $url = ADMIN_TEST_PATH.'/bookings/'.$booking->reference.'/cancel';
    $body = ['reason' => 'Guardian requested withdrawal'];
    $this->withToken(ADMIN_TEST_TOKEN)->postJson($url, $body)
        ->assertOk()->assertJsonPath('data.status', 'cancelled')
        ->assertJsonPath('data.reference', $booking->reference)
        ->assertJsonPath('data.refund_review_required', $paidBaisa > 0)
        ->assertJsonPath('data.paid_baisa', $paidBaisa);
    $this->postJson($url, $body)->assertOk();
    $this->postJson($url, ['reason' => 'Different'])->assertConflict();
    expect($booking->refresh()->state)->toBeInstanceOf(Cancelled::class)
        ->and($booking->admin_cancelled_by_user_id)->toBe($staff->id)
        ->and($booking->admin_cancelled_at)->not->toBeNull()
        ->and($booking->cancellation_reason)->toBe($body['reason'])
        ->and($booking->refund_review_required)->toBe($paidBaisa > 0)
        ->and($seat->refresh()->state)->toBe(SeatAllocationState::Released)
        ->and($contract->refresh()->state)->toBeInstanceOf(Voided::class)
        ->and($contract->contract_html)->toBe($html)
        ->and($contract->signed_name)->toBe('Original signer')
        ->and($contract->signed_at?->toIso8601String())->toBe($signedAt?->toIso8601String())
        ->and($contract->signature_path)->toBe($signaturePath)
        ->and($unsigned->refresh()->state)->toBeInstanceOf(Voided::class)
        ->and($previous->refresh()->superseded_at)->not->toBeNull()
        ->and($installment->refresh()->state)->toBe($paidBaisa > 0 ? BookingInstallmentState::Paid : BookingInstallmentState::Voided);
    expect(Storage::disk('local')->get($signaturePath))->toBe('original signature');
    if ($future !== null) {
        expect($future->refresh()->state)->toBe(BookingInstallmentState::Voided);
    }
    if ($payment !== null) {
        expect($payment->refresh()->state)->toBe(PaymentState::Paid);
        app(ConfirmThawaniPayment::class)->confirm($payment);
        app(ReserveBookingSeats::class)->execute($payment);
        expect($payment->refresh()->state)->toBe(PaymentState::Paid)
            ->and($seat->refresh()->state)->toBe(SeatAllocationState::Released);
    }
    expect(PaymentRefund::query()->count())->toBe(0);
    $delivery = $booking->webhookDeliveries()->where('event', 'booking.cancelled')->sole();
    expect(data_get($delivery->payload, 'data.booking.status'))->toBe('cancelled')
        ->and(data_get($delivery->payload, 'data.booking.reason'))->toBe($body['reason'])
        ->and(data_get($delivery->payload, 'data.booking.refund_review_required'))->toBe($paidBaisa > 0)
        ->and(data_get($delivery->payload, 'data.participants.0.contract_status'))->toBe('voided')
        ->and(data_get($delivery->payload, 'actor.type'))->toBe('assistant');
    $this->getJson(ADMIN_TEST_PATH.'/bookings?reference='.$booking->reference)
        ->assertOk()->assertJsonPath('data.0.refund_review_required', $paidBaisa > 0);
    expect(fn () => $unsigned->sign('data:image/png;base64,'.base64_encode('late signature'), 'Late signer'))
        ->toThrow(HttpException::class);
    expect($unsigned->refresh()->signed_at)->toBeNull();
    Http::assertNothingSent();
})->with([0, 4000, 10000]);

test('cancel is disabled by default, requires dedicated permission and rejects stale or pending-payment bookings', function () {
    $staff = adminIntegrationEmployee('Update:Booking', 'Approve:Booking');
    $booking = Booking::factory()->create(['state' => Approved::$name]);
    $url = ADMIN_TEST_PATH.'/bookings/'.$booking->reference.'/cancel';
    $body = ['reason' => 'Owner approved'];
    $this->postJson($url, $body)->assertUnauthorized();
    $this->withToken(ADMIN_TEST_TOKEN)->postJson($url, $body)->assertForbidden();
    config(['byruhaa.admin_integration.cancel_enabled' => true]);
    $this->postJson($url, $body)->assertForbidden();
    $staff->givePermissionTo(Permission::findOrCreate('Cancel:Booking', 'web'));
    $this->postJson($url, [])->assertUnprocessable();
    $this->postJson($url, ['reason' => '   '])->assertUnprocessable();
    $this->postJson(ADMIN_TEST_PATH.'/bookings/missing/cancel', $body)->assertNotFound();
    $pending = Booking::factory()->create();
    $this->postJson(ADMIN_TEST_PATH.'/bookings/'.$pending->reference.'/cancel', $body)->assertConflict();
    $rejected = Booking::factory()->create(['state' => Rejected::$name]);
    $this->postJson(ADMIN_TEST_PATH.'/bookings/'.$rejected->reference.'/cancel', $body)->assertConflict();
    $cancelledEvent = Booking::factory()->for(Event::factory()->state(['status' => EventStatus::Cancelled]))->create(['state' => Approved::$name]);
    $this->postJson(ADMIN_TEST_PATH.'/bookings/'.$cancelledEvent->reference.'/cancel', $body)->assertConflict();
    $schedule = BookingPaymentSchedule::factory()->for($booking)->create();
    $installment = BookingInstallment::factory()->for($schedule, 'paymentSchedule')->create();
    $payment = Payment::factory()->for($installment, 'bookingInstallment')->create(['state' => PaymentState::Pending]);
    $seat = BookingSeatAllocation::factory()->for($booking)->create();
    $this->postJson($url, $body)->assertConflict();
    expect($booking->refresh()->state)->toBeInstanceOf(Approved::class)
        ->and($booking->admin_cancelled_at)->toBeNull()
        ->and($seat->refresh()->state)->toBe(SeatAllocationState::Held)
        ->and($booking->webhookDeliveries()->where('event', 'booking.cancelled')->count())->toBe(0);
    $payment->update(['state' => PaymentState::Cancelled]);
    $this->postJson($url, $body)->assertOk();
    $staff->revokePermissionTo('Cancel:Booking');
    $this->postJson($url, $body)->assertForbidden();
});

test('late verified capture on an individually cancelled booking opens Finance review without automatic refund', function () {
    adminIntegrationEmployee('Cancel:Booking');
    config([
        'byruhaa.admin_integration.cancel_enabled' => true,
        'payments.default' => 'thawani',
        'thawani.mode' => 'test',
        'thawani.test.secret_key' => 'test_secret_key',
        'thawani.test.publishable_key' => 'test_publishable_key',
        'thawani.test.base_url' => 'https://uatcheckout.thawani.om/api/v1',
    ]);
    $booking = Booking::factory()->create(['state' => Approved::$name, 'total_baisa' => 10000]);
    $schedule = BookingPaymentSchedule::factory()->for($booking)->create(['total_baisa' => 10000]);
    $installment = BookingInstallment::factory()->for($schedule, 'paymentSchedule')->create(['amount_baisa' => 10000]);
    $payment = Payment::factory()->for($installment, 'bookingInstallment')->create([
        'amount_baisa' => 10000,
        'state' => PaymentState::Cancelled,
        'provider_session_id' => 'checkout_late_admin',
        'provider_payment_status' => 'cancelled',
    ]);
    $seat = BookingSeatAllocation::factory()->for($booking)->create();
    $this->withToken(ADMIN_TEST_TOKEN)->postJson(ADMIN_TEST_PATH.'/bookings/'.$booking->reference.'/cancel', ['reason' => 'Owner approved'])
        ->assertOk()->assertJsonPath('data.refund_review_required', false);
    Http::fake([
        'https://uatcheckout.thawani.om/api/v1/checkout/session/checkout_late_admin' => Http::response([
            'success' => true,
            'data' => [
                'session_id' => 'checkout_late_admin',
                'client_reference_id' => $payment->reference,
                'payment_id' => 'late_admin_payment',
                'payment_status' => 'paid',
                'total_amount' => 10000,
            ],
        ]),
    ]);
    app(ConfirmThawaniPayment::class)->confirm($payment);
    expect($payment->refresh()->state)->toBe(PaymentState::Paid)
        ->and($booking->refresh()->refund_review_required)->toBeTrue()
        ->and($booking->state)->toBeInstanceOf(Cancelled::class)
        ->and($seat->refresh()->state)->toBe(SeatAllocationState::Released)
        ->and(PaymentRefund::query()->count())->toBe(0);
    Http::assertSentCount(1);
});

test('Finance referral is filterable and only authorized staff can mark the review complete', function () {
    Http::fake([]);
    $integration = adminIntegrationEmployee('Cancel:Booking');
    config(['byruhaa.admin_integration.cancel_enabled' => true]);
    $booking = Booking::factory()->create(['state' => Approved::$name, 'total_baisa' => 10000]);
    $schedule = BookingPaymentSchedule::factory()->for($booking)->create();
    $installment = BookingInstallment::factory()->for($schedule, 'paymentSchedule')->create(['state' => BookingInstallmentState::Paid]);
    $payment = Payment::factory()->for($installment, 'bookingInstallment')->create(['state' => PaymentState::Paid, 'amount_baisa' => 10000]);
    $other = Booking::factory()->create();
    $this->withToken(ADMIN_TEST_TOKEN)->postJson(ADMIN_TEST_PATH.'/bookings/'.$booking->reference.'/cancel', ['reason' => 'Owner approved'])->assertOk();
    $reader = User::factory()->create();
    $reader->syncRoles([]);
    $reader->givePermissionTo(Permission::findOrCreate('ViewAny:Booking', 'web'));
    $this->actingAs($reader, 'web');
    Livewire::test(ListBookings::class)
        ->filterTable('refund_review_required', true)
        ->assertCanSeeTableRecords([$booking])->assertCanNotSeeTableRecords([$other])
        ->assertActionHidden(TestAction::make('completeRefundReview')->table($booking));

    $reader->givePermissionTo(Permission::findOrCreate('Update:PaymentRefund', 'web'));
    Livewire::test(ListBookings::class)
        ->assertActionVisible(TestAction::make('completeRefundReview')->table($booking))
        ->callAction(TestAction::make('completeRefundReview')->table($booking))
        ->assertHasNoActionErrors();
    expect($booking->refresh()->refund_review_required)->toBeFalse()
        ->and($booking->refund_reviewed_by_user_id)->toBe($reader->id)
        ->and($booking->refund_reviewed_at)->not->toBeNull()
        ->and($payment->refresh()->state)->toBe(PaymentState::Paid)
        ->and(PaymentRefund::query()->count())->toBe(0);
    Http::assertNothingSent();
});
