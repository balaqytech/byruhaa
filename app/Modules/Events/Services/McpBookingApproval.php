<?php

namespace App\Modules\Events\Services;

use App\Enums\EventStatus;
use App\Modules\Events\Models\Booking;
use App\Modules\Events\Models\Event;
use App\Modules\Events\States\Booking\PendingReview;
use App\Modules\Identity\Models\User;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;
use Laravel\Passport\Token;
use stdClass;

class McpBookingApproval
{
    public const string PERMISSION = 'Approve:Booking';

    public function __construct(private BookingApprovalService $approval) {}

    public function allowed(User $staff): bool
    {
        return $staff->checkPermissionTo(self::PERMISSION, 'web');
    }

    private function authorize(User $staff): void
    {
        abort_unless($this->allowed($staff), 403, 'You do not have permission to approve bookings.');
    }

    /** @return array{confirmation_id: string, expires_at: string} */
    public function prepare(User $staff, string $accessTokenId, string $reference): array
    {
        $this->authorize($staff);
        $booking = $this->bookingQuery()->where('reference', $reference)->first();
        abort_if($booking === null, 404, 'Booking not found.');

        $event = $booking->event;
        $this->ensurePending($booking, $event);

        $confirmationId = Str::uuid()->toString();
        $expiresAt = now()->addMinutes(5);

        DB::table('mcp_booking_approval_confirmations')->insert([
            'id' => $confirmationId,
            'booking_id' => $booking->id,
            'event_id' => $event->id,
            'staff_id' => $staff->getKey(),
            'access_token_id' => $accessTokenId,
            'snapshot' => $this->snapshot($booking, $event),
            'expires_at' => $expiresAt,
        ]);

        return ['confirmation_id' => $confirmationId, 'expires_at' => $expiresAt->toIso8601String()];
    }

    /** @return array{reference: string, event: string, starts_at: ?Carbon, participant_count: int, confirmed: bool, approved: bool} */
    public function preview(User $staff, string $confirmationId): array
    {
        $this->authorize($staff);

        $intent = $this->activeIntent($this->intents($staff, $confirmationId));
        abort_unless($this->activeTokens($staff, $intent->access_token_id)->exists(), 410, 'The Claude connection for this request has expired.');

        $booking = $this->bookingQuery()->whereKey($intent->booking_id)->firstOrFail();
        $event = $booking->event;

        if ($intent->approved_at === null) {
            $this->ensureUnchanged($intent, $booking, $event);
        }

        return [
            'reference' => $booking->reference,
            'event' => $event->name,
            'starts_at' => $event->starts_at,
            'participant_count' => $booking->familyMembers->count(),
            'confirmed' => $intent->confirmed_at !== null,
            'approved' => $intent->approved_at !== null,
        ];
    }

    public function confirm(User $staff, string $confirmationId): void
    {
        $this->authorize($staff);

        DB::transaction(function () use ($staff, $confirmationId): void {
            $query = $this->intents($staff, $confirmationId);
            $intent = $this->activeIntent((clone $query)->lockForUpdate());
            abort_unless($this->activeTokens($staff, $intent->access_token_id)->exists(), 410, 'The Claude connection for this request has expired.');

            if ($intent->confirmed_at !== null) {
                return;
            }

            $booking = $this->bookingQuery()->whereKey($intent->booking_id)->firstOrFail();
            $this->ensureUnchanged($intent, $booking, $booking->event);
            $query->update(['confirmed_at' => now()]);
        });
    }

    /** @return array{status: 'approved', reference: string} */
    public function approve(User $staff, string $accessTokenId, string $reference, string $confirmationId): array
    {
        $this->authorize($staff);

        return DB::transaction(function () use ($staff, $accessTokenId, $reference, $confirmationId): array {
            abort_if($this->activeTokens($staff, $accessTokenId)->lockForUpdate()->first() === null, 410, 'The Claude connection for this request has expired.');

            $query = $this->intents($staff, $confirmationId)->where('access_token_id', $accessTokenId);
            $intent = $this->activeIntent((clone $query)->lockForUpdate());
            abort_if($intent->confirmed_at === null, 409, 'The employee must confirm this booking in Byruha before approval.');

            $event = Event::query()->whereKey($intent->event_id)->lockForUpdate()->firstOrFail();
            $booking = Booking::query()->where('event_id', $event->id)->where('reference', $reference)
                ->whereKey($intent->booking_id)->lockForUpdate()->firstOrFail();

            if ($intent->approved_at === null) {
                $booking->load(['familyMembers' => fn ($members) => $members->lockForUpdate()]);
                $this->ensureUnchanged($intent, $booking, $event);
                $this->approval->approve($booking, $staff);
                $query->update(['approved_at' => now()]);
            }

            return ['status' => 'approved', 'reference' => $booking->reference];
        }, attempts: 3);
    }

    /** @return EloquentBuilder<Booking> */
    private function bookingQuery(): EloquentBuilder
    {
        return Booking::query()->with(['event', 'familyMembers']);
    }

    private function intents(User $staff, string $confirmationId): Builder
    {
        return DB::table('mcp_booking_approval_confirmations')
            ->where('id', $confirmationId)
            ->where('staff_id', $staff->getKey());
    }

    private function activeIntent(Builder $query): stdClass
    {
        $intent = $query->first();
        abort_if($intent === null, 404, 'Booking confirmation not found.');
        abort_unless(Carbon::parse($intent->expires_at)->isFuture(), 410, 'This confirmation has expired. Start a new approval request.');

        return $intent;
    }

    /** @return EloquentBuilder<Token> */
    private function activeTokens(User $staff, string $accessTokenId): EloquentBuilder
    {
        return Passport::token()->newQuery()
            ->whereKey($accessTokenId)
            ->where('user_id', $staff->getKey())
            ->where('revoked', false)
            ->where('expires_at', '>', now());
    }

    private function ensurePending(Booking $booking, Event $event): void
    {
        abort_unless($booking->state instanceof PendingReview && $event->status !== EventStatus::Cancelled, 409, 'This booking is no longer eligible for approval.');
        abort_if($booking->familyMembers->isEmpty(), 409, 'The booking must have at least one participant.');
    }

    private function ensureUnchanged(stdClass $intent, Booking $booking, Event $event): void
    {
        $this->ensurePending($booking, $event);
        abort_unless(hash_equals($intent->snapshot, $this->snapshot($booking, $event)), 409, 'The booking changed. Start a new approval request.');
    }

    private function snapshot(Booking $booking, Event $event): string
    {
        return hash('sha256', json_encode([
            $booking->reference,
            $booking->getRawOriginal('updated_at'),
            $booking->getRawOriginal('total_baisa'),
            $event->id,
            $event->name,
            $event->starts_at?->toIso8601String(),
            $event->getRawOriginal('updated_at'),
            $booking->familyMembers->pluck('family_member_id')->sort()->values()->all(),
        ], JSON_THROW_ON_ERROR));
    }
}
