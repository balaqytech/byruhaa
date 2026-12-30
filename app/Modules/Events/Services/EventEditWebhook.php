<?php

namespace App\Modules\Events\Services;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Models\User;
use App\Services\Webhooks\ByruhaaWebhookSender;
use Filament\Facades\Filament;
use Illuminate\Support\Arr;

final class EventEditWebhook
{
    /** @return array<string, mixed>|null */
    public function capture(Event $event, ?User $staff = null): ?array
    {
        if (! config('byruhaa.admin_integration.outbound_events_enabled') || ! ($staff ?? Filament::auth()->user()) instanceof User) {
            return null;
        }

        return $this->snapshot($event->newQuery()->whereKey($event->id)->lockForUpdate()->firstOrFail());
    }

    /** @param array<string, mixed>|null $before */
    public function publish(Event $event, ?array $before, ?User $staff = null): void
    {
        $staff ??= Filament::auth()->user();

        if ($before === null || ! $staff instanceof User) {
            return;
        }

        $event = $event->newQuery()->whereKey($event->id)->firstOrFail();
        $changed = array_keys(array_filter(
            $this->snapshot($event),
            fn (mixed $value, string $key): bool => $before[$key] !== $value,
            ARRAY_FILTER_USE_BOTH,
        ));

        if ($changed !== []) {
            app(ByruhaaWebhookSender::class)->sendEventUpdated($event, $changed, $staff);
        }
    }

    /**
     * @param  list<int|null>  $eventIds
     * @return array<int, array{Event, array<string, mixed>}>
     */
    public function captureDiscounts(array $eventIds): array
    {
        $snapshots = [];
        if (! config('byruhaa.admin_integration.outbound_events_enabled') || ! Filament::auth()->user() instanceof User) {
            return $snapshots;
        }

        $ids = array_values(array_unique(array_filter($eventIds)));
        sort($ids);

        foreach (Event::query()->whereKey($ids)->orderBy('id')->lockForUpdate()->get() as $event) {
            $snapshots[$event->id] = [$event, $this->snapshot($event)];
        }

        return $snapshots;
    }

    /** @param array<int, array{Event, array<string, mixed>}> $snapshots */
    public function publishDiscounts(array $snapshots): void
    {
        foreach ($snapshots as [$event, $before]) {
            $this->publish($event, $before);
        }
    }

    /** @return array<string, mixed> */
    private function snapshot(Event $event): array
    {
        // Compare persisted fields; ignore timestamps and implicit model dirtiness.
        $base = Arr::only($event->getRawOriginal(), [
            'name', 'slug', 'status', 'enrollment_status', 'starts_at', 'ends_at',
            'seat_capacity', 'price_baisa', 'currency', 'priority', 'requires_contract',
        ]);

        return [
            ...$base,
            'price_tiers' => $event->priceTiers()->reorder('id')
                ->get(['id', 'name', 'position', 'seat_capacity', 'price_baisa', 'currency', 'is_active'])
                ->map(fn ($tier): array => $tier->getRawOriginal())->all(),
            'discounts' => $event->discounts()->reorder('id')
                ->get(['id', 'name', 'amount_baisa', 'currency', 'starts_at', 'ends_at', 'minimum_family_members', 'maximum_family_members', 'is_active'])
                ->map(fn ($discount): array => $discount->getRawOriginal())->all(),
        ];
    }
}
