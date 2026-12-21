<?php

namespace App\Modules\Events\Services;

use App\Enums\EventStatus;
use App\Modules\Events\Models\Booking;
use App\Modules\Events\Models\Event;
use App\Modules\Events\States\Booking\Approved;
use App\Modules\Events\States\Booking\PendingReview;
use App\Modules\Events\States\Booking\Rejected;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\DB;

class AdminIntegrationBookingReview
{
    public function __construct(private BookingApprovalService $approval) {}

    /** @return array{reference: string, status: string} */
    public function review(User $staff, string $reference, ?string $reason): array
    {
        $approved = $reason === null;

        return DB::transaction(function () use ($staff, $reference, $reason, $approved): array {
            $eventId = Booking::query()->where('reference', $reference)->value('event_id');
            abort_if($eventId === null, 404, 'Booking not found.');

            // Match the MCP and event cancellation order: event before booking.
            $event = Event::query()->whereKey($eventId)->lockForUpdate()->firstOrFail();
            $booking = Booking::query()->where('event_id', $event->id)
                ->where('reference', $reference)->lockForUpdate()->firstOrFail();

            $sameDecision = $booking->reviewed_by_user_id === $staff->id
                && ($approved
                    ? $booking->state instanceof Approved
                    : $booking->state instanceof Rejected && $booking->review_notes === $reason);

            if (! $sameDecision) {
                abort_unless($booking->state instanceof PendingReview && $event->status !== EventStatus::Cancelled, 409, 'This booking is no longer eligible for review.');

                if ($approved) {
                    $booking = $this->approval->approve($booking, $staff);
                } else {
                    // The integration never changes financial records or starts a refund.
                    // Serialize with installment-payment creation before checking payment history.
                    $installments = $booking->installments()->lockForUpdate()->get(['booking_installments.id']);
                    foreach ($installments as $installment) {
                        $payment = $installment->payments()->whereNotIn('state', ['failed', 'cancelled'])
                            ->lockForUpdate()->first(['id']);
                        abort_if($payment !== null, 409, 'A payment exists; review this booking in the staff panel.');
                    }
                    $booking->forceFill([
                        'reviewed_by_user_id' => $staff->id,
                        'reviewed_at' => now(),
                        'review_notes' => $reason,
                    ])->save();
                    $booking->state->transitionTo(Rejected::class);
                }
            }

            return ['reference' => $booking->reference, 'status' => (string) $booking->state->getValue()];
        }, attempts: 3);
    }
}
