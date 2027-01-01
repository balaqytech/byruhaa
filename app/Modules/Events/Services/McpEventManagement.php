<?php

namespace App\Modules\Events\Services;

use App\Enums\CouponType;
use App\Enums\EventEnrollmentStatus;
use App\Enums\EventStatus;
use App\Enums\EventType;
use App\Modules\Events\Models\Booking;
use App\Modules\Events\Models\Coupon;
use App\Modules\Events\Models\Discount;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventPaymentPlan;
use App\Modules\Events\Models\EventPriceTier;
use App\Modules\Identity\Models\User;
use App\Support\Mcp\StaffMcpRevision;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

final class McpEventManagement
{
    private const array PERMISSIONS = [
        'create_event' => 'Create:Event',
        'update_event' => 'Update:Event',
        'create_event_discount' => 'Create:Discount',
        'update_event_discount' => 'Update:Discount',
        'create_event_price_tier' => 'Update:Event',
        'update_event_price_tier' => 'Update:Event',
        'create_event_coupon' => 'Create:Coupon',
        'update_event_coupon' => 'Update:Coupon',
        'create_event_payment_plan' => 'Create:EventPaymentPlan',
        'update_event_payment_plan' => 'Update:EventPaymentPlan',
        'reject_booking' => 'Update:Booking',
        'cancel_booking' => 'Cancel:Booking',
    ];

    public function __construct(
        private EventEditWebhook $webhook,
        private AdminIntegrationBookingReview $review,
        private AdminIntegrationBookingCancellation $cancellation,
        private BookingPaymentSummary $payments,
    ) {}

    public function allowed(User $staff, string $operation): bool
    {
        $permission = self::PERMISSIONS[$operation] ?? null;

        return config('staff-mcp.enabled') && $permission !== null
            && ($permission === 'Cancel:Booking'
                ? $staff->checkPermissionTo($permission, 'web')
                : ($staff->isPanelAdministrator() || $staff->can($permission)));
    }

    /** @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    public function validate(string $operation, array $arguments): array
    {
        $eventRules = [
            'name' => ['string', 'max:255'],
            'type' => [Rule::enum(EventType::class)],
            'status' => [Rule::in(['draft', 'published', 'archived'])],
            'enrollment_status' => [Rule::enum(EventEnrollmentStatus::class)],
            'requires_contract' => ['nullable', 'boolean'],
            'subtitle' => ['nullable', 'string', 'max:255'],
            'excerpt' => ['nullable', 'string', 'max:500'],
            'location' => ['nullable', 'string', 'max:255'],
            'schedule_text' => ['nullable', 'string', 'max:255'],
            'priority' => ['integer', 'min:0', 'max:1000'],
            'event_date' => ['nullable', 'date_format:Y-m-d'],
            'interest_requires_student' => ['boolean'],
            'interest_minimum_grade' => ['nullable', 'integer', 'min:1', 'max:12'],
            'interest_maximum_grade' => ['nullable', 'integer', 'min:1', 'max:12'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date'],
            'minimum_age' => ['integer', 'min:1', 'max:120'],
            'maximum_age' => ['integer', 'min:1', 'max:120'],
            'seat_capacity' => ['integer', 'min:1', 'max:1000000'],
            'price_baisa' => ['integer', 'min:0', 'max:2147483647'],
            'booking_approval_mode' => ['nullable', Rule::in(['manual', 'auto'])],
        ];
        $discountRules = [
            'name' => ['string', 'max:255'],
            'amount_baisa' => ['integer', 'min:0', 'max:2147483647'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date'],
            'minimum_family_members' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'maximum_family_members' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'is_active' => ['boolean'],
        ];
        $tierRules = [
            'name' => ['string', 'max:255'],
            'position' => ['integer', 'min:1', 'max:1000000'],
            'seat_capacity' => ['integer', 'min:1', 'max:1000000'],
            'price_baisa' => ['integer', 'min:0', 'max:2147483647'],
            'is_active' => ['boolean'],
        ];
        $couponRules = [
            'name' => ['string', 'max:255'],
            'type' => [Rule::enum(CouponType::class)],
            'amount_baisa' => ['nullable', 'integer', 'min:0', 'max:2147483647'],
            'percentage_basis_points' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'expires_at' => ['date'],
            'minimum_family_members' => ['integer', 'min:1', 'max:1000000'],
            'maximum_family_members' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'maximum_uses' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'maximum_uses_per_customer' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'is_active' => ['boolean'],
        ];
        $planRules = [
            'name' => ['string', 'max:255'],
            'is_active' => ['boolean'],
            'installments' => ['array', 'list', 'min:1', 'max:24'],
            'installments.*' => ['array:name,sequence,percentage,due_date'],
            'installments.*.name' => ['nullable', 'string', 'max:255'],
            'installments.*.sequence' => ['required', 'integer', 'min:1', 'distinct'],
            'installments.*.percentage' => ['required', 'integer', 'min:1', 'max:100'],
            'installments.*.due_date' => ['required', 'date_format:Y-m-d'],
        ];
        $rules = match ($operation) {
            'create_event' => [
                'slug' => ['required', 'string', 'max:255', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', 'unique:events,slug'],
                ...$eventRules,
            ],
            'update_event' => ['slug' => ['required', 'string', 'max:255'], ...$eventRules],
            'create_event_discount' => ['slug' => ['required', 'string', 'max:255'], ...$discountRules],
            'update_event_discount' => ['slug' => ['required', 'string', 'max:255'], 'discount_id' => ['required', 'integer', 'min:1'], ...$discountRules],
            'create_event_price_tier' => ['slug' => ['required', 'string', 'max:255'], ...$tierRules],
            'update_event_price_tier' => ['slug' => ['required', 'string', 'max:255'], 'tier_id' => ['required', 'integer', 'min:1'], ...$tierRules],
            'create_event_coupon' => ['slug' => ['required', 'string', 'max:255'], 'code' => ['required', 'string', 'max:255'], ...$couponRules],
            'update_event_coupon' => ['slug' => ['required', 'string', 'max:255'], 'coupon_id' => ['required', 'integer', 'min:1'], ...$couponRules],
            'create_event_payment_plan' => ['slug' => ['required', 'string', 'max:255'], ...$planRules],
            'update_event_payment_plan' => ['slug' => ['required', 'string', 'max:255'], 'plan_id' => ['required', 'integer', 'min:1'], ...$planRules],
            'reject_booking', 'cancel_booking' => ['reference' => ['required', 'string', 'max:100'], 'reason' => ['required', 'string', 'max:1000']],
            default => abort(404),
        };
        if ($operation === 'create_event') {
            unset($rules['status'], $rules['enrollment_status']);
        }
        $required = match ($operation) {
            'create_event' => ['name', 'type', 'minimum_age', 'maximum_age', 'seat_capacity', 'price_baisa'],
            'create_event_discount' => ['name', 'amount_baisa'],
            'create_event_price_tier' => ['name', 'position', 'seat_capacity', 'price_baisa'],
            'create_event_coupon' => ['code', 'name', 'type', 'expires_at'],
            'create_event_payment_plan' => ['name', 'installments'],
            default => [],
        };
        foreach ($required as $field) {
            array_unshift($rules[$field], 'required');
        }
        foreach ($rules as $field => &$fieldRules) {
            if (! in_array('nullable', $fieldRules, true) && ! in_array('required', $fieldRules, true)) {
                array_unshift($fieldRules, 'filled');
            }
        }
        unset($fieldRules);
        if (isset($arguments['reason']) && is_string($arguments['reason'])) {
            $arguments['reason'] = trim($arguments['reason']);
        }
        abort_if(array_diff(array_keys($arguments), array_keys($rules)) !== [], 422, 'Unknown or unsupported field.');
        $data = Validator::make($arguments, $rules)->validate();
        abort_if(str_starts_with($operation, 'update_')
            && Arr::except($data, ['slug', 'discount_id', 'tier_id', 'coupon_id', 'plan_id']) === [], 422, 'At least one change is required.');

        if (isset($data['installments'])) {
            $installments = $data['installments'];
            abort_unless(is_array($installments) && array_is_list($installments), 422, 'Installments must be a list.');
            $total = 0;
            foreach ($installments as $installment) {
                abort_unless(is_array($installment) && isset($installment['percentage']) && is_numeric($installment['percentage']), 422, 'Invalid installment.');
                $total += (int) $installment['percentage'];
            }
            abort_unless($total === 100, 422, 'Installment percentages must total 100.');
        }

        return $data;
    }

    /** @param array<string, mixed> $data
     * @return array<string, mixed>|null
     */
    public function snapshot(string $operation, array $data, bool $lock = false): ?array
    {
        if ($operation === 'create_event') {
            return null;
        }
        if (in_array($operation, ['reject_booking', 'cancel_booking'], true)) {
            $eventId = Booking::query()->where('reference', $data['reference'])->value('event_id');
            abort_if($eventId === null, 404, 'Booking not found.');
            $event = Event::query()->whereKey($eventId)->when($lock, fn ($query) => $query->lockForUpdate())->firstOrFail();
            $booking = Booking::query()->where('event_id', $eventId)->where('reference', $data['reference'])
                ->when($lock, fn ($query) => $query->lockForUpdate())->firstOrFail();

            if ($lock) {
                foreach ($booking->installments()->lockForUpdate()->get(['booking_installments.*']) as $installment) {
                    $installment->payments()->lockForUpdate()->get(['id']);
                }
            }
            $this->payments->load(new Collection([$booking]));

            return ['event_title' => $event->name, ...$this->payments->forBooking($booking), ...Arr::only($booking->getRawOriginal(), ['reference', 'event_id', 'state', 'updated_at', 'total_baisa', 'reviewed_at', 'refund_review_required'])];
        }
        $event = Event::query()->where('slug', $data['slug'])->when($lock, fn ($query) => $query->lockForUpdate())->firstOrFail();
        abort_if($event->status === EventStatus::Cancelled, 409, 'A cancelled event cannot be edited.');
        if ($operation === 'update_event_discount') {
            return $event->discounts()->whereKey($data['discount_id'])->when($lock, fn ($query) => $query->lockForUpdate())->firstOrFail()
                ->getRawOriginal();
        }

        if ($operation === 'update_event_price_tier') {
            return $event->priceTiers()->whereKey($data['tier_id'])->when($lock, fn ($query) => $query->lockForUpdate())->firstOrFail()->getRawOriginal();
        }
        if ($operation === 'update_event_coupon') {
            return $event->coupons()->whereKey($data['coupon_id'])->when($lock, fn ($query) => $query->lockForUpdate())->firstOrFail()->getRawOriginal();
        }
        if ($operation === 'update_event_payment_plan') {
            $plan = $event->paymentPlans()->whereKey($data['plan_id'])->when($lock, fn ($query) => $query->lockForUpdate())->firstOrFail();

            return [...$plan->getRawOriginal(), 'installments' => $plan->installments()->when($lock, fn ($query) => $query->lockForUpdate())->get()->map(fn ($installment): array => $installment->getRawOriginal())->all()];
        }

        return $event->getRawOriginal();
    }

    /** @param array<string, mixed> $data
     * @param  array<string, mixed>|null  $before
     * @return array<string, mixed>
     */
    public function execute(User $staff, string $operation, array $data, ?array $before, ?string $expectedRevision = null): array
    {
        abort_unless($this->allowed($staff, $operation), 403, 'Staff permission required.');

        return DB::transaction(function () use ($staff, $operation, $data, $before, $expectedRevision): array {
            // Validate again, including uniqueness, under the domain lock.
            $data = $this->validate($operation, $data);
            $current = $this->snapshot($operation, $data, lock: true);
            abort_unless($current === $before, 409, 'Record changed; review a new request.');
            abort_if($expectedRevision !== null && ! hash_equals(StaffMcpRevision::of($current), $expectedRevision), 409, 'Record changed; read the current record first.');
            if ($operation === 'reject_booking') {
                return $this->review->review($staff, $data['reference'], $data['reason']);
            }
            if ($operation === 'cancel_booking') {
                return $this->cancellation->cancel($staff, $data['reference'], $data['reason']);
            }
            if ($operation === 'create_event') {
                // A new event is always a draft; publication is a separate reviewed action.
                $event = new Event([...$data, 'status' => EventStatus::Draft, 'enrollment_status' => EventEnrollmentStatus::BookingClosed, 'currency' => 'OMR']);
                $this->validateEvent($event);
                $event->save();

                return ['slug' => $event->slug, 'status' => $event->status->value];
            }
            $event = Event::query()->where('slug', $data['slug'])->lockForUpdate()->firstOrFail();
            $webhookBefore = $this->webhook->capture($event, $staff);
            if ($operation === 'update_event') {
                $event->fill(Arr::except($data, ['slug']));
                $this->validateEvent($event);
                $event->save();
                $this->webhook->publish($event, $webhookBefore, $staff);

                return ['slug' => $event->slug, 'status' => $event->status->value, 'updated' => array_keys(Arr::except($data, ['slug']))];
            }
            if (in_array($operation, ['create_event_price_tier', 'update_event_price_tier'], true)) {
                $tier = $operation === 'create_event_price_tier'
                    ? new EventPriceTier(['event_id' => $event->id, 'currency' => $event->currency])
                    : $event->priceTiers()->whereKey($data['tier_id'])->lockForUpdate()->firstOrFail();
                $tier->fill(Arr::except($data, ['slug', 'tier_id']));
                abort_if($tier->price_baisa > $event->price_baisa, 422, 'Tier price cannot exceed base price.');
                $tier->save();
                $this->webhook->publish($event, $webhookBefore, $staff);

                return ['slug' => $event->slug, 'tier_id' => $tier->id, 'price_baisa' => $tier->price_baisa];
            }
            if (in_array($operation, ['create_event_coupon', 'update_event_coupon'], true)) {
                $coupon = $operation === 'create_event_coupon'
                    ? new Coupon(['event_id' => $event->id, 'currency' => $event->currency])
                    : $event->coupons()->whereKey($data['coupon_id'])->lockForUpdate()->firstOrFail();
                $coupon->fill(Arr::except($data, ['slug', 'coupon_id']));
                if ($operation === 'create_event_coupon') {
                    $coupon->code = Coupon::normalizeCode($coupon->code);
                    abort_if($coupon->code === '' || Coupon::query()->where('code', $coupon->code)->exists(), 422, 'Coupon code already exists or is empty.');
                }
                abort_if($coupon->type === CouponType::FixedAmountPerMember && $coupon->amount_baisa === null, 422, 'Amount is required.');
                abort_if($coupon->type === CouponType::PercentagePerMember && $coupon->percentage_basis_points === null, 422, 'Percentage is required.');
                abort_if($coupon->maximum_family_members !== null && $coupon->maximum_family_members < $coupon->minimum_family_members, 422, 'Invalid family member range.');
                $coupon->save();

                return ['slug' => $event->slug, 'coupon_id' => $coupon->id, 'code' => $coupon->code, 'is_active' => $coupon->is_active];
            }
            if (in_array($operation, ['create_event_payment_plan', 'update_event_payment_plan'], true)) {
                $plan = $operation === 'create_event_payment_plan'
                    ? new EventPaymentPlan(['event_id' => $event->id])
                    : $event->paymentPlans()->whereKey($data['plan_id'])->lockForUpdate()->firstOrFail();
                $plan->fill(Arr::except($data, ['slug', 'plan_id', 'installments']));
                $plan->save();
                if (isset($data['installments'])) {
                    $plan->installments()->delete();
                    $plan->installments()->createMany($data['installments']);
                }

                return ['slug' => $event->slug, 'plan_id' => $plan->id, 'is_active' => $plan->is_active];
            }
            $discount = $operation === 'create_event_discount'
                ? new Discount(['event_id' => $event->id, 'currency' => $event->currency])
                : $event->discounts()->whereKey($data['discount_id'])->lockForUpdate()->firstOrFail();
            $discount->fill(Arr::except($data, ['slug', 'discount_id']));
            abort_if($discount->starts_at !== null && $discount->ends_at !== null && $discount->ends_at->lt($discount->starts_at), 422, 'Discount dates are invalid.');
            abort_if($discount->minimum_family_members !== null && $discount->maximum_family_members !== null
                && $discount->maximum_family_members < $discount->minimum_family_members, 422, 'Discount family member range is invalid.');
            $discount->save();
            $this->webhook->publish($event, $webhookBefore, $staff);

            return ['slug' => $event->slug, 'discount_id' => $discount->id, 'is_active' => $discount->is_active, 'amount_baisa' => $discount->amount_baisa];
        }, attempts: 3);
    }

    private function validateEvent(Event $event): void
    {
        abort_if($event->minimum_age > $event->maximum_age, 422, 'Event age range is invalid.');
        abort_if($event->starts_at !== null && $event->ends_at !== null && $event->ends_at->lt($event->starts_at), 422, 'Event dates are invalid.');
    }
}
