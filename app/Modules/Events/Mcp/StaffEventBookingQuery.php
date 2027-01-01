<?php

namespace App\Modules\Events\Mcp;

use App\Modules\Events\Models\Booking;
use App\Modules\Events\Models\Event;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

class StaffEventBookingQuery
{
    private const array EVENT_COLUMNS = ['id', 'slug', 'name', 'starts_at', 'ends_at', 'status', 'enrollment_status', 'requires_contract', 'priority', 'event_date'];

    /** @return Builder<Event> */
    public function events(): Builder
    {
        return Event::query()->select(self::EVENT_COLUMNS);
    }

    /** @return Builder<Booking> */
    public function bookings(): Builder
    {
        return Booking::query()
            ->select(['id', 'event_id', 'reference', 'state', 'contract_required', 'reviewed_at'])
            ->with('event:'.implode(',', self::EVENT_COLUMNS))
            ->with('familyMembers.contract')
            ->withCount('familyMembers');
    }

    /** @return array{slug: string, name: string, starts_at: ?string, ends_at: ?string, status: string, enrollment_status: string, requires_contract: ?bool, priority: int, event_date: ?string} */
    public function event(Event $event): array
    {
        return [
            'slug' => $event->slug,
            'name' => $event->name,
            'starts_at' => $event->starts_at?->toIso8601String(),
            'ends_at' => $event->ends_at?->toIso8601String(),
            'status' => $event->status->value,
            'enrollment_status' => $event->enrollment_status->value,
            'requires_contract' => $event->requires_contract,
            'priority' => $event->priority,
            'event_date' => $event->event_date?->toDateString(),
        ];
    }

    /** @return array{reference: string, state: string, participant_count: int, contract_status: string, event: array<string, mixed>} */
    public function booking(Booking $booking): array
    {
        return [
            'reference' => $booking->reference,
            'state' => (string) $booking->state->getValue(),
            'contract_status' => $booking->contractStatus(),
            'participant_count' => (int) $booking->family_members_count,
            'event' => $this->event($booking->event),
        ];
    }

    /**
     * @template T of Event|Booking
     *
     * @param  LengthAwarePaginator<int, T>  $page
     * @param  callable(T): array<string, mixed>  $serialize
     * @return array{items: list<array<string, mixed>>, total: int, page: int, per_page: int}
     */
    public function page(LengthAwarePaginator $page, callable $serialize): array
    {
        return [
            'items' => array_values(array_map($serialize, $page->items())),
            'total' => $page->total(),
            'page' => $page->currentPage(),
            'per_page' => $page->perPage(),
        ];
    }
}
