<?php

namespace App\Modules\Events\Mcp\Tools;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Mcp\StaffReadTool;
use App\Support\Mcp\StaffMcpRevision;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class GetEventDetails extends StaffReadTool
{
    protected string $name = 'get_event_details';

    protected string $description = 'Read detailed event settings, dates, seat availability and prices in baisa. Does not expose contracts or participant data.';

    protected string $permission = 'View:Event';

    public function schema(JsonSchema $schema): array
    {
        return ['slug' => $schema->string()->max(255)->required()];
    }

    protected function rules(): array
    {
        return ['slug' => ['required', 'string', 'max:255']];
    }

    protected function read(array $arguments): ?array
    {
        $event = Event::query()->where('slug', $arguments['slug'])->first();

        return $event === null ? null : [
            ...$event->only(['slug', 'name', 'type', 'status', 'enrollment_status', 'requires_contract', 'booking_approval_mode', 'subtitle', 'excerpt', 'location', 'schedule_text', 'starts_at', 'ends_at', 'minimum_age', 'maximum_age', 'seat_capacity', 'price_baisa', 'currency', 'priority', 'interest_requires_student', 'interest_minimum_grade', 'interest_maximum_grade']),
            'event_date' => $event->event_date?->toDateString(),
            'revision' => StaffMcpRevision::of($event->getRawOriginal()),
            'remaining_seats' => $event->remainingSeats(),
            'held_seats' => $event->heldSeatsCount(),
            'reserved_seats' => $event->reservedSeatsCount(),
            'price_tiers' => $event->priceTiers()->get()->map(fn ($tier): array => [...$tier->only(['id', 'name', 'position', 'seat_capacity', 'price_baisa', 'currency', 'is_active']), 'revision' => StaffMcpRevision::of($tier->getRawOriginal())])->all(),
        ];
    }
}
