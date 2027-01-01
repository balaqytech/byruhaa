<?php

namespace App\Modules\Events\Services;

use App\Enums\BookingInstallmentState;
use App\Enums\EventStatus;
use App\Enums\PaymentState;
use App\Modules\Events\Actions\ReleaseBookingSeats;
use App\Modules\Events\Models\Booking;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventAddonOrder;
use App\Modules\Events\Models\EventContract;
use App\Modules\Events\States\Booking\Approved;
use App\Modules\Events\States\Booking\Cancelled;
use App\Modules\Events\States\Contract\Voided;
use App\Modules\Identity\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

class AdminIntegrationBookingCancellation
{
    public function __construct(private ReleaseBookingSeats $releaseSeats, private BookingPaymentSummary $paymentSummary) {}

    /** @return array{reference: string, status: string, refund_review_required: bool, paid_baisa: int, currency: string} */
    public function cancel(User $staff, string $reference, string $reason): array
    {
        return DB::transaction(function () use ($staff, $reference, $reason): array {
            $eventId = Booking::query()->where('reference', $reference)->value('event_id');
            abort_if($eventId === null, 404, 'Booking not found.');
            $event = Event::query()->whereKey($eventId)->lockForUpdate()->firstOrFail();
            $booking = Booking::query()->where('event_id', $event->id)->where('reference', $reference)->lockForUpdate()->firstOrFail();

            $sameDecision = $booking->state instanceof Cancelled
                && $booking->admin_cancelled_at !== null
                && $booking->admin_cancelled_by_user_id === $staff->id
                && $booking->cancellation_reason === $reason;

            if (! $sameDecision) {
                abort_unless($booking->state instanceof Approved && $event->status !== EventStatus::Cancelled, 409, 'This booking is no longer eligible for cancellation.');

                // Serialize with initiation of checkout. An unresolved attempt may still capture funds.
                $installments = $booking->installments()->lockForUpdate()->get(['booking_installments.*']);
                foreach ($installments as $installment) {
                    $pending = $installment->payments()->where('state', PaymentState::Pending->value)->lockForUpdate()->first(['id']);
                    abort_if($pending !== null, 409, 'A payment is in progress; reconcile or close it in the staff panel before cancelling.');
                    $installment->payments()->lockForUpdate()->get(['id']);
                }

                $this->paymentSummary->load(new Collection([$booking]));
                $summary = $this->paymentSummary->forBooking($booking);
                $booking->forceFill([
                    'cancellation_reason' => $reason,
                    'admin_cancelled_at' => now(),
                    'admin_cancelled_by_user_id' => $staff->id,
                    'refund_review_required' => $summary['paid_baisa'] > 0 || EventAddonOrder::query()->where('booking_id', $booking->id)->whereNotNull('paid_at')->exists(),
                ])->save();

                // Preserve signed text, signature bytes and timestamps; void only the active contracts.
                $contracts = EventContract::query()
                    ->whereHas('bookingFamilyMember', fn ($query) => $query->where('booking_id', $booking->id))
                    ->whereNull('superseded_at')->lockForUpdate()->get();
                foreach ($contracts as $contract) {
                    if (! $contract->state instanceof Voided) {
                        $contract->state->transitionTo(Voided::class);
                    }
                }
                $booking->installments()->where('state', BookingInstallmentState::Pending->value)
                    ->update(['state' => BookingInstallmentState::Voided->value]);

                // The booking transition emits the normal durable cancellation webhook.
                $booking->state->transitionTo(Cancelled::class);
                $this->releaseSeats->execute($booking, releaseCapturedBooking: true);
            }

            $this->paymentSummary->load(new Collection([$booking]));
            $summary = $this->paymentSummary->forBooking($booking);

            return [
                'reference' => $booking->reference,
                'status' => (string) $booking->state->getValue(),
                'refund_review_required' => $booking->refund_review_required,
                'paid_baisa' => $summary['paid_baisa'],
                'currency' => $booking->currency,
            ];
        }, attempts: 3);
    }
}
