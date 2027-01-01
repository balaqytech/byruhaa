<?php

namespace App\Jobs;

use App\Enums\EventStatus;
use App\Modules\Events\Models\Booking;
use App\Modules\Events\Services\EventAddonRefunds;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ProcessBookingAddonCancellation implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public int $bookingId) {}

    public function uniqueId(): string
    {
        return (string) $this->bookingId;
    }

    public function handle(EventAddonRefunds $refunds): void
    {
        $booking = Booking::query()->find($this->bookingId);
        if ($booking === null || $booking->event?->status === EventStatus::Cancelled) {
            return;
        }

        $refunds->cancelBooking($booking, $booking->cancellation_reason ?? 'Booking cancelled.', autoRefund: false);
    }
}
