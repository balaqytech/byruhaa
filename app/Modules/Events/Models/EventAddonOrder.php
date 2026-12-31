<?php

namespace App\Modules\Events\Models;

use App\Support\HumanReference;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property Carbon $expires_at
 * @property Carbon|null $paid_at
 * @property Carbon|null $cancelled_at
 */
class EventAddonOrder extends Model
{
    protected $fillable = ['booking_id', 'reference', 'idempotency_key', 'request_hash', 'status', 'total_baisa', 'currency', 'payment_reference', 'checkout_url', 'expires_at', 'paid_at', 'cancelled_at'];

    protected $hidden = ['checkout_url'];

    protected $attributes = ['status' => 'pending_payment', 'currency' => 'OMR'];

    protected static function booted(): void
    {
        static::creating(function (EventAddonOrder $order): void {
            $order->reference ??= HumanReference::next('event_addon_order');
        });
    }

    protected function casts(): array
    {
        return ['total_baisa' => 'integer', 'checkout_url' => 'encrypted', 'expires_at' => 'datetime', 'paid_at' => 'datetime', 'cancelled_at' => 'datetime'];
    }

    /** @return BelongsTo<Booking, $this> */
    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    /** @return HasMany<EventAddonRefundRequest, $this> */
    public function refundRequests(): HasMany
    {
        return $this->hasMany(EventAddonRefundRequest::class);
    }

    /** @return HasMany<EventAddonOrderLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(EventAddonOrderLine::class);
    }
}
