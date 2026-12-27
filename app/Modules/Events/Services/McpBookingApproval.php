<?php

namespace App\Modules\Events\Services;

use App\Enums\EventStatus;
use App\Modules\Events\Models\Booking;
use App\Modules\Events\Models\Event;
use App\Modules\Events\States\Booking\Approved;
use App\Modules\Events\States\Booking\PendingReview;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;

class McpBookingApproval
{
    public const string PERMISSION = 'Approve:Booking';

    public function __construct(private BookingApprovalService $approval) {}

    public function allowed(User $staff): bool
    {
        return config('staff-mcp.enabled') && $staff->checkPermissionTo(self::PERMISSION, 'web');
    }

    /** @return array{status: 'approved', reference: string} */
    public function approve(User $staff, string $accessTokenId, string $reference): array
    {
        abort_unless($this->allowed($staff), 403, 'You do not have permission to approve bookings.');

        return DB::transaction(function () use ($staff, $accessTokenId, $reference): array {
            $token = Passport::token()->newQuery()->whereKey($accessTokenId)
                ->where('user_id', $staff->getKey())
                ->where('revoked', false)->where('expires_at', '>', now())
                ->lockForUpdate()->first();
            abort_if($token === null, 410, 'The MCP connection has expired.');

            $eventId = Booking::query()->where('reference', $reference)->value('event_id');
            abort_if($eventId === null, 404, 'Booking not found.');

            $event = Event::query()->whereKey($eventId)->lockForUpdate()->firstOrFail();
            $booking = Booking::query()->where('event_id', $event->id)->where('reference', $reference)
                ->lockForUpdate()->firstOrFail();

            abort_if($event->status === EventStatus::Cancelled, 409, 'This booking is no longer eligible for approval.');

            if (! ($booking->state instanceof Approved && $booking->reviewed_by_user_id === $staff->getKey())) {
                abort_unless($booking->state instanceof PendingReview, 409, 'This booking is no longer eligible for approval.');
                $this->approval->approve($booking, $staff);
            }

            return ['status' => 'approved', 'reference' => $booking->reference];
        }, attempts: 3);
    }
}
