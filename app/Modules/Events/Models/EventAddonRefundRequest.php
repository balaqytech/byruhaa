<?php

namespace App\Modules\Events\Models;

use App\Support\HumanReference;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property Carbon|null $reviewed_at
 * @property string|null $provider_operation_key
 */
class EventAddonRefundRequest extends Model
{
    protected $fillable = ['event_addon_order_id', 'reference', 'idempotency_key', 'request_hash', 'status', 'reason', 'requested_baisa', 'currency', 'payment_reference', 'reviewed_by_user_id', 'reviewed_at', 'provider_operation_key'];

    protected $attributes = ['status' => 'pending_review'];

    protected static function booted(): void
    {
        static::creating(function (EventAddonRefundRequest $refund): void {
            $refund->reference ??= HumanReference::next('event_addon_refund');
        });
    }

    protected function casts(): array
    {
        return ['requested_baisa' => 'integer', 'reviewed_at' => 'datetime'];
    }

    /** @return BelongsTo<EventAddonOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(EventAddonOrder::class, 'event_addon_order_id');
    }

    /** @return HasMany<EventAddonRefundRequestLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(EventAddonRefundRequestLine::class);
    }
}
