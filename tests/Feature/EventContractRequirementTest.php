<?php

use App\Enums\EventEnrollmentStatus;
use App\Modules\Events\Actions\CreateFullPaymentSchedule;
use App\Modules\Events\Models\Booking;
use App\Modules\Events\Models\BookingFamilyMember;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Services\BookingApprovalService;
use App\Modules\Identity\Models\Customer;
use App\Modules\Identity\Models\FamilyMember;
use Illuminate\Validation\ValidationException;

test('unresolved contract requirement and empty required terms prevent booking', function () {
    $event = Event::factory()->create(['requires_contract' => null]);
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
