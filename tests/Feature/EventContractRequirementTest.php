<?php

use App\Enums\EventEnrollmentStatus;
use App\Modules\Events\Actions\CreateFullPaymentSchedule;
use App\Modules\Events\Models\Booking;
use App\Modules\Events\Models\BookingFamilyMember;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Services\BookingApprovalService;
use App\Modules\Identity\Models\Customer;
use App\Modules\Identity\Models\FamilyMember;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

test('unresolved contract requirement and empty required terms prevent booking', function () {
    $event = Event::factory()->create(['requires_contract' => null, 'enrollment_status' => EventEnrollmentStatus::InterestOpen]);
    $event->enrollment_status = EventEnrollmentStatus::BookingOpen;
    expect($event->canBook())->toBeFalse();
    $event->requires_contract = true;
    $event->contract_terms_html = '<p>&nbsp;</p>';
    expect($event->canBook())->toBeFalse();
    $event->requires_contract = false;
    expect($event->canBook())->toBeTrue();
});

test('contract free approval skips contracts and allows a full payment schedule even after event changes', function () {
    $customer = Customer::factory()->create();
    $event = Event::factory()->create(['requires_contract' => false, 'contract_terms_html' => null]);
    $booking = Booking::factory()->for($customer)->for($event)->create();
    $member = FamilyMember::factory()->for($customer)->create();
    $participant = BookingFamilyMember::factory()->for($booking)->for($member)->create();

    $booking = app(BookingApprovalService::class)->approve($booking);
    expect($booking->contractStatus())->toBe('not_required')
        ->and($participant->contract()->exists())->toBeFalse();

    $event->update(['requires_contract' => true, 'contract_terms_html' => '<p>new terms</p>']);
    expect($booking->refresh()->contractStatus())->toBe('not_required');
    expect(app(CreateFullPaymentSchedule::class)->execute($booking)->exists)->toBeTrue();
});

test('required contract snapshot remains pending and blocks payment after event changes', function () {
    $customer = Customer::factory()->create();
    $event = Event::factory()->create(['contract_terms_html' => '<p>original terms</p>']);
    $booking = Booking::factory()->for($customer)->for($event)->create();
    $member = FamilyMember::factory()->for($customer)->create();
    $participant = BookingFamilyMember::factory()->for($booking)->for($member)->create();
    $booking = app(BookingApprovalService::class)->approve($booking);

    $event->update(['requires_contract' => false, 'contract_terms_html' => '<p>new terms</p>']);
    expect($booking->refresh()->contractStatus())->toBe('pending')
        ->and($booking->contract_terms_snapshot)->toBe('<p>original terms</p>')
        ->and($participant->contract()->firstOrFail()->contract_html)->toContain('original terms');

    expect(fn () => app(CreateFullPaymentSchedule::class)->execute($booking))->toThrow(ValidationException::class);
});

test('staff cannot change an unresolved event to booking open', function () {
    $event = Event::factory()->create(['requires_contract' => null, 'enrollment_status' => EventEnrollmentStatus::InterestOpen]);
    expect(fn () => $event->update(['enrollment_status' => EventEnrollmentStatus::BookingOpen]))->toThrow(ValidationException::class);
});

test('new events cannot be created booking open without a decided contract policy', function () {
    expect(fn () => Event::factory()->create(['requires_contract' => null]))->toThrow(ValidationException::class)
        ->and(fn () => Event::factory()->create(['requires_contract' => true, 'contract_terms_html' => '<p>&nbsp;</p>']))->toThrow(ValidationException::class);
});

test('UChat exposes contract-free booking flow and approval webhook without a signature event', function (): void {
    Queue::fake();
    config([
        'byruhaa.uchat.api_token' => 'contract-v1-test',
        'byruhaa.uchat.owner_key_secret' => 'owner-test',
        'byruhaa.uchat.webhook_url' => 'https://partner.test/events',
        'byruhaa.uchat.webhook_bearer_token' => 'outbound-test',
        'byruhaa.uchat.webhook_signing_secret' => 'signing-test',
        'byruhaa.approval_mechanism' => 'manual',
    ]);
    $this->withToken('contract-v1-test')->withHeader('X-WhatsApp-Phone', '91234567');
    $customer = Customer::factory()->create(['phone_number' => '+96891234567']);
    $member = FamilyMember::factory()->for($customer)->create(['birth_date' => now()->subYears(12)]);
    $event = Event::factory()->create(['requires_contract' => false, 'contract_terms_html' => null, 'price_baisa' => 0]);
    $undecided = Event::factory()->create(['requires_contract' => null, 'enrollment_status' => EventEnrollmentStatus::InterestOpen]);
    $this->getJson('/api/v1/events/'.$event->slug)->assertOk()->assertJsonPath('data.requires_contract', false);
    $this->getJson('/api/v1/integrations/uchat/events/'.$undecided->slug)->assertOk()->assertJsonPath('data.requires_contract', null)->assertJsonPath('data.can_book', false);
    $path = '/api/v1/integrations/uchat/bookings';
    $bookingResponse = $this->withHeader('Idempotency-Key', 'contract-free-test')->postJson($path, ['event_id' => $event->id, 'family_member_ids' => [$member->id]])
        ->assertCreated()->assertJsonPath('data.contract_status', 'not_required')->assertJsonPath('data.state', 'pending_review');
    $booking = Booking::query()->where('reference', $bookingResponse->json('data.reference'))->firstOrFail();
    $this->getJson($path.'/'.$booking->reference)->assertOk()->assertJsonPath('data.contract_status', 'not_required');
    $booking = app(BookingApprovalService::class)->approve($booking);
    $approval = $booking->webhookDeliveries()->where('event', 'booking.approved')->firstOrFail()->dispatch_payload;
    expect(data_get($approval, 'data.booking.contract_status'))->toBe('not_required')
        ->and(data_get($approval, 'data.event.requires_contract'))->toBeFalse();
    $event->update(['requires_contract' => true, 'contract_terms_html' => '<p>new terms</p>']);
    $this->getJson($path.'?event_id='.$event->id)->assertOk()->assertJsonPath('data.0.contract_status', 'not_required');
    $this->postJson($path.'/'.$booking->reference.'/payments', [])->assertSuccessful()->assertJsonPath('data.state', 'paid');
    expect($booking->webhookDeliveries()->where('event', 'booking.contracts_signed')->exists())->toBeFalse();
    $this->actingAs($customer, 'customer')->get(route('customer.bookings.show', $booking))
        ->assertOk()->assertSee(__('ui.bookings.contract_not_required'))->assertDontSee(__('ui.bookings.contract_pending'));
});
