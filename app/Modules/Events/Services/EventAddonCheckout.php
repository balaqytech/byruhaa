<?php

namespace App\Modules\Events\Services;

use App\Enums\BookingInstallmentState;
use App\Exceptions\IdempotencyConflict;
use App\Modules\Events\Models\Booking;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventAddon;
use App\Modules\Events\Models\EventAddonCart;
use App\Modules\Events\Models\EventAddonOrder;
use App\Modules\Events\Models\EventAddonOrderLine;
use App\Modules\Events\Models\EventAddonPolicy;
use App\Modules\Events\Models\EventAddonRule;
use App\Modules\Events\Settings\EventAddonSettings;
use App\Modules\Events\States\Booking\Approved;
use App\Services\Webhooks\UchatWebhookTransport;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class EventAddonCheckout
{
    public function __construct(private EventAddonSettings $settings, private ?UchatWebhookTransport $webhooks = null) {}

    public function booking(int $customerId, string $reference): Booking
    {
        return Booking::query()->where('customer_id', $customerId)->where('reference', $reference)->firstOrFail();
    }

    public function purchaseLink(Booking $booking): ?string
    {
        return $this->eligibility($booking) === null
            ? route('customer.bookings.addons', ['reference' => $booking->reference])
            : null;
    }

    /** @return array<string, mixed> */
    public function catalog(Booking $booking): array
    {
        $policy = $this->policy($booking);
        $reason = $this->eligibility($booking);
        $addons = ($reason === null || $reason === 'addons_sales_closed')
            ? EventAddon::query()->where('event_id', $booking->event_id)->where('enabled', true)->with('rules')->orderBy('position')->orderBy('id')->get()
            : collect();
        $booking->loadMissing('familyMembers.familyMember');
        $existing = EventAddonOrderLine::query()->whereHas('order', fn ($query) => $query->where('booking_id', $booking->id))->with('order')->get()->groupBy('booking_family_member_id');
        $participants = $booking->familyMembers->map(function ($participant) use ($addons, $existing, $reason): array {
            $current = $existing->get($participant->id, collect());
            $claims = $current->where('active_claim', true)->pluck('event_addon_id')->all();

            return [
                'booking_family_member_id' => $participant->id,
                'name' => $participant->familyMember?->name,
                'addons' => $addons->map(function (EventAddon $addon) use ($claims, $reason): array {
                    $capacity = $this->available($addon);

                    return [
                        'id' => $addon->id, 'code' => $addon->code, 'name' => $addon->name,
                        'description' => $addon->description, 'amount_baisa' => $addon->unit_price_baisa,
                        'available' => $reason === null && $addon->unit_price_baisa > 0 && $capacity !== 0 && ! in_array($addon->id, $claims, true),
                        'remaining_capacity' => $capacity,
                        'constraints' => $addon->rules->map(fn (EventAddonRule $rule): array => ['type' => $rule->type, 'addon_id' => $rule->related_event_addon_id])->all(),
                    ];
                })->values()->all(),
                'selections' => $current->map(fn (EventAddonOrderLine $line): array => [
                    'order_reference' => $line->order?->reference, 'addon_id' => $line->event_addon_id,
                    'name' => $line->addon_name_snapshot, 'amount_baisa' => $line->unit_price_baisa,
                    'status' => $line->status,
                ])->values()->all(),
            ];
        });

        return [
            'booking_reference' => $booking->reference,
            'event_id' => $booking->event_id,
            'eligible' => $reason === null,
            'addons_url' => $reason === null ? route('customer.bookings.addons', ['reference' => $booking->reference]) : null,
            'denial_reason' => $reason,
            'closes_at' => $policy?->sales_close_at?->toIso8601String(),
            'currency' => $booking->currency,
            'participants' => $participants->values()->all(),
        ];
    }

    /** @return array<string, mixed> */
    public function orderData(EventAddonOrder $order): array
    {
        $order->loadMissing(['booking', 'lines.participant.familyMember', 'refundRequests.lines']);

        return [
            'reference' => $order->reference,
            'booking_reference' => $order->booking?->reference,
            'status' => $order->status,
            'total_baisa' => $order->total_baisa,
            'currency' => $order->currency,
            'payment_reference' => $order->payment_reference,
            'expires_at' => $order->expires_at->toIso8601String(),
            'paid_at' => $order->paid_at?->toIso8601String(),
            'paid_baisa' => $order->paid_at === null ? 0 : $order->total_baisa,
            'refunded_baisa' => $order->refundRequests->where('status', 'refunded')->where('payment_reference', $order->payment_reference)->sum('requested_baisa'),
            'refund_requests' => $order->refundRequests->map(fn ($refund): array => ['reference' => $refund->reference, 'status' => $refund->status, 'requested_baisa' => $refund->requested_baisa, 'line_ids' => $refund->lines->pluck('event_addon_order_line_id')->all()])->values()->all(),
            'lines' => $order->lines->map(fn (EventAddonOrderLine $line): array => [
                'id' => $line->id,
                'booking_family_member_id' => $line->booking_family_member_id,
                'participant_name' => $line->participant?->familyMember?->name,
                'addon_id' => $line->event_addon_id,
                'code' => $line->addon_code_snapshot,
                'name' => $line->addon_name_snapshot,
                'amount_baisa' => $line->unit_price_baisa,
                'status' => $line->status,
            ])->values()->all(),
        ];
    }

    private function lockBooking(Booking $booking): Booking
    {
        // Serialize capacity and policy changes for this event, then protect the booking.
        Event::query()->whereKey($booking->event_id)->lockForUpdate()->firstOrFail();

        return Booking::query()->whereKey($booking->id)->lockForUpdate()->firstOrFail();
    }

    private function policy(Booking $booking): ?EventAddonPolicy
    {
        return EventAddonPolicy::query()->where('event_id', $booking->event_id)->first();
    }

    public function eligibility(Booking $booking): ?string
    {
        if (! $this->settings->enabled) {
            return 'addons_disabled';
        }
        $policy = $this->policy($booking);
        if (! $policy?->enabled) {
            return 'addons_disabled';
        }
        if (! $booking->event?->isPublished() || $booking->event->cancellation()->exists()) {
            return 'event_unavailable';
        }
        if (! $booking->state instanceof Approved || ! $booking->contractsSatisfied()) {
            return 'booking_not_confirmed';
        }
        $booking->loadMissing('paymentSchedule.installments');
        $installments = $booking->paymentSchedule?->installments;
        if ($installments === null || $installments->isEmpty() || ! $installments->every(fn ($installment): bool => $installment->state === BookingInstallmentState::Paid)) {
            return 'booking_not_fully_paid';
        }
        if ($policy->sales_close_at === null || now()->greaterThanOrEqualTo($policy->sales_close_at)) {
            return 'addons_sales_closed';
        }

        return null;
    }

    private function assertEligible(Booking $booking): void
    {
        if (($error = $this->eligibility($booking)) !== null) {
            throw ValidationException::withMessages(['booking' => $error]);
        }
    }

    private function cartFor(Booking $booking): EventAddonCart
    {
        return EventAddonCart::query()->firstOrCreate(['booking_id' => $booking->id]);
    }

    /** @return array<string, mixed> */
    public function cart(Booking $booking): array
    {
        $cart = EventAddonCart::query()->where('booking_id', $booking->id)->first();
        if ($cart === null) {
            $cart = new EventAddonCart(['booking_id' => $booking->id, 'revision' => 0]);
            $cart->setRelation('lines', new Collection);
        }

        return $this->quote($cart, $booking);
    }

    /** @return array<string, mixed> */
    public function add(Booking $booking, int $participantId, int $addonId): array
    {
        return DB::transaction(function () use ($booking, $participantId, $addonId): array {
            $booking = $this->lockBooking($booking);
            $this->assertEligible($booking);
            $booking->familyMembers()->findOrFail($participantId);
            $addon = EventAddon::query()->where('event_id', $booking->event_id)->where('enabled', true)->findOrFail($addonId);
            if ($addon->currency !== $booking->currency || $addon->unit_price_baisa < 1) {
                throw ValidationException::withMessages(['addon_id' => 'currency_mismatch']);
            }
            $cart = $this->cartFor($booking);
            $line = $cart->lines()->firstOrCreate(['booking_family_member_id' => $participantId, 'event_addon_id' => $addonId]);
            if ($line->wasRecentlyCreated) {
                $cart->increment('revision');
            }

            return $this->quote($cart->fresh(), $booking);
        });
    }

    /** @return array<string, mixed> */
    public function remove(Booking $booking, int $lineId): array
    {
        return DB::transaction(function () use ($booking, $lineId): array {
            $booking = $this->lockBooking($booking);
            $cart = $this->cartFor($booking);
            $line = $cart->lines()->find($lineId);
            if ($line !== null) {
                $line->delete();
                $cart->increment('revision');
            }

            return $this->quote($cart->fresh(), $booking);
        });
    }

    /** Active claims reserve capacity until a verified release, not simply until the wall-clock deadline. */
    private function available(EventAddon $addon): ?int
    {
        if ($addon->capacity === null) {
            return null;
        }

        return max(0, $addon->capacity - $addon->orderLines()->where('active_claim', true)->count());
    }

    /** @return array<string, mixed> */
    private function quote(EventAddonCart $cart, Booking $booking): array
    {
        $cart->loadMissing('lines.addon');
        $errors = [];
        $lines = [];
        $proposed = [];
        $counts = [];
        foreach ($cart->lines->sortBy('id') as $line) {
            $addon = $line->addon;
            if ($addon === null || ! $addon->enabled || $addon->event_id !== $booking->event_id || $addon->currency !== $booking->currency || $addon->unit_price_baisa < 1 || ! $booking->familyMembers()->whereKey($line->booking_family_member_id)->exists()) {
                $errors[] = ['line_id' => $line->id, 'code' => 'addon_unavailable'];

                continue;
            }
            $participant = $line->booking_family_member_id;
            $proposed[$participant][] = $addon->id;
            $counts[$addon->id] = ($counts[$addon->id] ?? 0) + 1;
            $lines[] = [
                'id' => $line->id, 'booking_family_member_id' => $participant,
                'addon_id' => $addon->id, 'code' => $addon->code, 'name' => $addon->name,
                'amount_baisa' => $addon->unit_price_baisa,
                'remaining_capacity' => $this->available($addon),
            ];
        }

        $rules = EventAddonRule::query()->whereHas('addon', fn ($query) => $query->where('event_id', $booking->event_id))->get();
        foreach ($proposed as $participantId => $newIds) {
            $active = EventAddonOrderLine::query()->where('booking_family_member_id', $participantId)->where('active_claim', true)->get(['event_addon_id', 'status']);
            $activeIds = $active->pluck('event_addon_id')->all();
            $paidIds = $active->where('status', 'paid')->pluck('event_addon_id')->all();
            $all = array_unique([...$activeIds, ...$newIds]);
            $satisfiesPrereq = array_unique([...$paidIds, ...$newIds]);
            foreach ($newIds as $id) {
                if (in_array($id, $activeIds, true)) {
                    $errors[] = ['booking_family_member_id' => $participantId, 'addon_id' => $id, 'code' => 'addon_already_selected'];
                }
                foreach ($rules as $rule) {
                    if ($rule->type === 'requires' && $rule->event_addon_id === $id && ! in_array($rule->related_event_addon_id, $satisfiesPrereq, true)) {
                        $errors[] = ['booking_family_member_id' => $participantId, 'addon_id' => $id, 'code' => 'addon_prerequisite_missing'];
                    }
                    if ($rule->type === 'excludes' && (($rule->event_addon_id === $id && in_array($rule->related_event_addon_id, $all, true)) || ($rule->related_event_addon_id === $id && in_array($rule->event_addon_id, $all, true)))) {
                        $errors[] = ['booking_family_member_id' => $participantId, 'addon_id' => $id, 'code' => 'addon_conflict'];
                    }
                }
            }
        }
        foreach ($lines as $line) {
            if ($line['remaining_capacity'] !== null && $counts[$line['addon_id']] > $line['remaining_capacity']) {
                $errors[] = ['line_id' => $line['id'], 'code' => 'addon_capacity_unavailable'];
            }
        }
        if (($error = $this->eligibility($booking)) !== null) {
            $errors[] = ['code' => $error];
        }
        $total = array_sum(array_column($lines, 'amount_baisa'));
        $snapshot = array_map(static fn (array $line): array => [$line['booking_family_member_id'], $line['addon_id'], $line['amount_baisa'], $line['name']], $lines);
        $hash = hash('sha256', json_encode([$booking->id, $cart->revision, $booking->currency, $snapshot], JSON_THROW_ON_ERROR));

        return ['booking_reference' => $booking->reference, 'revision' => $cart->revision, 'lines' => $lines, 'currency' => $booking->currency, 'total_baisa' => $total, 'quote_hash' => $hash, 'valid' => $errors === [] && count($lines) > 0, 'errors' => $errors];
    }

    public function reserve(Booking $booking, string $idempotencyKey, int $cartRevision, string $quoteHash): EventAddonOrder
    {
        return DB::transaction(function () use ($booking, $idempotencyKey, $cartRevision, $quoteHash): EventAddonOrder {
            $booking = $this->lockBooking($booking);
            $requestHash = hash('sha256', json_encode([$booking->id, $cartRevision, $quoteHash], JSON_THROW_ON_ERROR));
            $existing = EventAddonOrder::query()->where('booking_id', $booking->id)->where('idempotency_key', $idempotencyKey)->first();
            if ($existing !== null) {
                if (! hash_equals($existing->request_hash, $requestHash)) {
                    throw new IdempotencyConflict;
                }

                return $existing->load('lines');
            }

            $this->assertEligible($booking);
            $cart = $this->cartFor($booking);
            $quote = $this->quote($cart, $booking);
            if ($cart->revision !== $cartRevision || ! hash_equals($quote['quote_hash'], $quoteHash)) {
                throw new IdempotencyConflict;
            }
            if (! $quote['valid']) {
                throw ValidationException::withMessages(['cart' => array_column($quote['errors'], 'code') ?: ['addon_cart_empty']]);
            }
            $policy = $this->policy($booking);
            $minutes = $policy === null ? $this->settings->checkout_minutes : ($policy->checkout_minutes ?? $this->settings->checkout_minutes);
            if ($minutes < 1 || $minutes > 1440) {
                throw ValidationException::withMessages(['checkout' => 'addon_checkout_policy_invalid']);
            }

            $order = EventAddonOrder::query()->create([
                'booking_id' => $booking->id, 'idempotency_key' => $idempotencyKey,
                'request_hash' => $requestHash, 'status' => 'pending_payment',
                'total_baisa' => $quote['total_baisa'], 'currency' => $booking->currency,
                'expires_at' => now()->addMinutes($minutes),
            ]);
            foreach ($quote['lines'] as $line) {
                $order->lines()->create([
                    'booking_family_member_id' => $line['booking_family_member_id'],
                    'event_addon_id' => $line['addon_id'],
                    'addon_code_snapshot' => $line['code'],
                    'addon_name_snapshot' => $line['name'],
                    'unit_price_baisa' => $line['amount_baisa'],
                    'currency' => $booking->currency, 'status' => 'reserved', 'active_claim' => true,
                ]);
            }
            $cart->lines()->delete();
            $cart->increment('revision');

            ($this->webhooks ?? app(UchatWebhookTransport::class))->record($order, [
                'event' => 'event_addon_order.created',
                'domain' => 'events',
                'occurred_at' => now()->toJSON(),
                'customer_phone' => $booking->customer?->phone_number,
                'data' => ['order' => $this->orderData($order->fresh()), 'booking' => ['reference' => $booking->reference]],
            ], deliveryKey: 'created');

            return $order->load('lines');
        });
    }
}
