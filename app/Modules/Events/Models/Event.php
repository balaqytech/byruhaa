<?php

namespace App\Modules\Events\Models;

use App\Casts\MoneyBaisaCast;
use App\Enums\EventEnrollmentStatus;
use App\Enums\EventStatus;
use App\Enums\EventType;
use App\Enums\SeatAllocationState;
use App\Models\EventCancellation;
use App\Modules\Events\States\Booking\Approved;
use Brick\Money\Money;
use Database\Factories\EventFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use OwenIt\Auditing\Auditable as AuditableTrait;
use OwenIt\Auditing\Contracts\Auditable as AuditableContract;

/**
 * @property bool|null $requires_contract
 * @property bool $interest_requires_student
 * @property int|null $interest_minimum_grade
 * @property int|null $interest_maximum_grade
 * @property array<int, array<string, mixed>>|null $interest_extra_fields
 * @property int $id
 * @property string $name
 * @property string $slug
 * @property EventType $type
 * @property EventStatus $status
 * @property EventEnrollmentStatus $enrollment_status
 * @property string|null $booking_approval_mode
 * @property string|null $landing_page_key
 * @property string|null $subtitle
 * @property string|null $excerpt
 * @property array<int, string>|null $card_topics
 * @property string|null $description_html
 * @property string|null $contract_terms_html
 * @property array<int, array<string, mixed>>|null $participant_extra_fields
 * @property string|null $location
 * @property string|null $schedule_text
 * @property Carbon|null $event_date
 * @property Carbon|null $starts_at
 * @property Carbon|null $ends_at
 * @property int $minimum_age
 * @property int $maximum_age
 * @property int $priority
 * @property int $seat_capacity
 * @property int $price_baisa
 * @property string $currency
 * @property-read Money $price
 * @property-read Collection<int, Discount> $availableDiscounts
 */
#[Fillable(['name', 'slug', 'type', 'status', 'enrollment_status', 'priority', 'booking_approval_mode', 'landing_page_key', 'subtitle', 'excerpt', 'card_topics', 'description_html', 'contract_terms_html', 'requires_contract', 'participant_extra_fields', 'interest_requires_student', 'interest_minimum_grade', 'interest_maximum_grade', 'interest_extra_fields', 'location', 'schedule_text', 'event_date', 'starts_at', 'ends_at', 'minimum_age', 'maximum_age', 'seat_capacity', 'price', 'price_baisa', 'currency'])]
class Event extends Model implements AuditableContract
{
    /** @use HasFactory<EventFactory> */
    use AuditableTrait, HasFactory;

    /**
     * @var array<int, string>
     */
    protected $auditInclude = [
        'name',
        'slug',
        'type',
        'status',
        'enrollment_status',
        'priority',
        'landing_page_key',
        'requires_contract',
        'interest_requires_student',
        'interest_minimum_grade',
        'interest_maximum_grade',
        'interest_extra_fields',
        'subtitle',
        'excerpt',
        'location',
        'schedule_text',
        'event_date',
        'starts_at',
        'ends_at',
        'minimum_age',
        'maximum_age',
        'seat_capacity',
        'price_baisa',
        'currency',
    ];

    protected static function newFactory(): EventFactory
    {
        return EventFactory::new();
    }

    /**
     * @var array<string, mixed>
     */
    protected $attributes = [
        'priority' => 0,
        'price_baisa' => 0,
        'currency' => 'OMR',
        'interest_requires_student' => false,
        'enrollment_status' => EventEnrollmentStatus::ComingSoon->value,
    ];

    protected static function booted(): void
    {
        static::saving(function (Event $event): void {
            $priority = filter_var($event->getAttributes()['priority'] ?? null, FILTER_VALIDATE_INT);
            if ($priority === false || $priority < 0 || $priority > 1000) {
                throw ValidationException::withMessages(['priority' => 'أولوية التسويق يجب أن تكون عدداً صحيحاً من 0 إلى 1000.']);
            }

            $minimumGrade = $event->interest_minimum_grade ?? 1;
            $maximumGrade = $event->interest_maximum_grade ?? 12;
            if ($minimumGrade < 1 || $maximumGrade > 12 || $minimumGrade > $maximumGrade) {
                throw ValidationException::withMessages(['interest_minimum_grade' => 'نطاق الصفوف غير صالح.']);
            }
            if ($event->enrollment_status === EventEnrollmentStatus::BookingOpen
                && (! $event->exists || $event->isDirty(['enrollment_status', 'requires_contract', 'contract_terms_html', 'status']))
                && ! $event->contractConfigurationIsReady()) {
                throw ValidationException::withMessages(['requires_contract' => 'حدد اشتراط العقد واستكمل نصه إن كان مطلوبًا قبل فتح الحجز.']);
            }

            if (! $event->exists) {
                return;
            }

            if ($event->isDirty('seat_capacity')) {
                $minimumCapacity = max(
                    $event->unavailableSeatsCount(),
                    (int) $event->priceTiers()->sum('seat_capacity'),
                );

                if ($event->seat_capacity < $minimumCapacity) {
                    throw ValidationException::withMessages([
                        'seat_capacity' => __('ui.messages.event_capacity_below_usage'),
                    ]);
                }
            }

            if ($event->isDirty('price_baisa') && (int) $event->priceTiers()->max('price_baisa') > $event->price_baisa) {
                throw ValidationException::withMessages([
                    'price' => __('ui.messages.event_price_below_tiers'),
                ]);
            }
        });
    }

    /**
     * @return HasMany<Booking, $this>
     */
    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class);
    }

    /**
     * @return HasMany<Discount, $this>
     */
    public function discounts(): HasMany
    {
        return $this->hasMany(Discount::class);
    }

    /**
     * @return HasMany<Coupon, $this>
     */
    public function coupons(): HasMany
    {
        return $this->hasMany(Coupon::class);
    }

    /**
     * @return HasMany<EventPaymentPlan, $this>
     */
    public function paymentPlans(): HasMany
    {
        return $this->hasMany(EventPaymentPlan::class);
    }

    /**
     * @return HasMany<EventPriceTier, $this>
     */
    public function priceTiers(): HasMany
    {
        return $this->hasMany(EventPriceTier::class)->orderBy('position');
    }

    /**
     * @return HasMany<BookingSeatAllocation, $this>
     */
    public function seatAllocations(): HasMany
    {
        return $this->hasMany(BookingSeatAllocation::class);
    }

    /** @return HasMany<EventInterest, $this> */
    public function eventInterests(): HasMany
    {
        return $this->hasMany(EventInterest::class);
    }

    /** @return HasOne<EventCancellation, $this> */
    public function cancellation(): HasOne
    {
        return $this->hasOne(EventCancellation::class);
    }

    /** @return HasMany<EventAddon, $this> */
    public function addons(): HasMany
    {
        return $this->hasMany(EventAddon::class);
    }

    /** @return HasOne<EventAddonPolicy, $this> */
    public function addonPolicy(): HasOne
    {
        return $this->hasOne(EventAddonPolicy::class);
    }

    /** @return HasManyThrough<EventAddonOrder, Booking, $this> */
    public function addonOrders(): HasManyThrough
    {
        return $this->hasManyThrough(EventAddonOrder::class, Booking::class);
    }

    public function canExpressInterest(): bool
    {
        return $this->isPublished() && $this->enrollment_status->canExpressInterest();
    }

    public function canBook(): bool
    {
        return $this->isPublished() && $this->enrollment_status->canBook() && $this->contractConfigurationIsReady();
    }

    public function contractConfigurationIsReady(): bool
    {
        return $this->requires_contract === false
            || ($this->requires_contract === true && preg_match('/[^\s\p{Z}]/u', html_entity_decode(strip_tags($this->contract_terms_html ?? ''))) === 1);
    }

    public function isComingSoon(): bool
    {
        return $this->enrollment_status === EventEnrollmentStatus::ComingSoon;
    }

    public function approvedSeatsCount(): int
    {
        return BookingFamilyMember::query()
            ->whereHas('booking', fn ($query) => $query
                ->where('event_id', $this->id)
                ->where('state', Approved::$name))
            ->count();
    }

    public function remainingSeats(): int
    {
        return max(0, $this->seat_capacity - $this->unavailableSeatsCount());
    }

    public function reservedSeatsCount(): int
    {
        return (int) $this->seatAllocations()
            ->where('state', SeatAllocationState::Reserved->value)
            ->sum('seat_count');
    }

    public function heldSeatsCount(): int
    {
        return (int) $this->seatAllocations()
            ->where('state', SeatAllocationState::Held->value)
            ->sum('seat_count');
    }

    public function unavailableSeatsCount(): int
    {
        if (array_key_exists('unavailable_seats_count', $this->attributes)) {
            return (int) $this->attributes['unavailable_seats_count'];
        }

        return (int) $this->seatAllocations()
            ->whereIn('state', [SeatAllocationState::Held->value, SeatAllocationState::Reserved->value])
            ->sum('seat_count');
    }

    public function isPublished(): bool
    {
        return $this->status === EventStatus::Published;
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => EventStatus::class,
            'enrollment_status' => EventEnrollmentStatus::class,
            'type' => EventType::class,
            'participant_extra_fields' => 'array',
            'requires_contract' => 'boolean',
            'interest_requires_student' => 'boolean',
            'interest_minimum_grade' => 'integer',
            'interest_maximum_grade' => 'integer',
            'interest_extra_fields' => 'array',
            'card_topics' => 'array',
            'event_date' => 'date',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'minimum_age' => 'integer',
            'maximum_age' => 'integer',
            'priority' => 'integer',
            'seat_capacity' => 'integer',
            'price' => MoneyBaisaCast::of('price_baisa'),
            'price_baisa' => 'integer',
        ];
    }
}
