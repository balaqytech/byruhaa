<?php

namespace App\Modules\Events\Services;

use App\Modules\Events\Models\Booking;
use App\Modules\Events\Models\Event;
use App\Modules\Events\States\Booking\Approved;
use App\Modules\Identity\Models\User;
use App\Services\Webhooks\ByruhaaWebhookSender;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BookingApprovalService
{
    public function __construct(
        private ContractRenderer $contractRenderer,
        private ByruhaaWebhookSender $webhookSender,
    ) {}

    public function approve(Booking $booking, ?User $reviewer = null, ?string $reviewNotes = null): Booking
    {
        $booking = DB::transaction(function () use ($booking, $reviewer, $reviewNotes): Booking {
            $event = Event::query()->whereKey($booking->event_id)->lockForUpdate()->firstOrFail();
            $booking = Booking::query()
                ->whereKey($booking->id)
                ->with(['event', 'customer', 'familyMembers.familyMember', 'familyMembers.contract'])
                ->lockForUpdate()
                ->firstOrFail();

            $requestedSeats = $booking->familyMembers->count();

            if ($requestedSeats < 1) {
                throw ValidationException::withMessages([
                    'booking' => __('ui.messages.booking_requires_family_member'),
                ]);
            }

            if (! $event->contractConfigurationIsReady()) {
                throw ValidationException::withMessages(['booking' => 'يجب تحديد متطلبات العقد واستكمال نصه قبل اعتماد الحجز.']);
            }

            $booking->setRelation('event', $event);
            $booking->forceFill([
                'contract_required' => $event->requires_contract,
                'contract_terms_snapshot' => $event->requires_contract === true ? $event->contract_terms_html : null,
                'reviewed_by_user_id' => $reviewer?->id,
                'reviewed_at' => now(),
                'review_notes' => $reviewNotes,
            ])->save();

            $booking->state->transitionTo(Approved::class);

            if ($booking->contractRequired()) {
                foreach ($booking->familyMembers as $bookingFamilyMember) {
                    $bookingFamilyMember->setRelation('booking', $booking);
                    $bookingFamilyMember->contract()->firstOrCreate([], [
                        'contract_html' => $this->contractRenderer->html($bookingFamilyMember),
                    ]);
                }
            }

            $this->webhookSender->sendBookingApproved($booking);

            return $booking->refresh();
        });

        return $booking;
    }
}
