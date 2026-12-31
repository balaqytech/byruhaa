<?php

namespace App\Modules\Events\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property Carbon|null $released_at
 * @property bool|null $active_claim
 */
class EventAddonOrderLine extends Model
{
    protected $fillable = ['event_addon_order_id', 'booking_family_member_id', 'event_addon_id', 'addon_code_snapshot', 'addon_name_snapshot', 'unit_price_baisa', 'currency', 'status', 'active_claim', 'released_at'];

    protected $attributes = ['status' => 'reserved', 'active_claim' => true];

    protected function casts(): array
    {
        return ['unit_price_baisa' => 'integer', 'active_claim' => 'boolean', 'released_at' => 'datetime'];
    }

    /** @return BelongsTo<EventAddonOrder, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(EventAddonOrder::class, 'event_addon_order_id');
    }

    /** @return BelongsTo<EventAddon, $this> */
    public function addon(): BelongsTo
    {
        return $this->belongsTo(EventAddon::class, 'event_addon_id');
    }

    /** @return BelongsTo<BookingFamilyMember, $this> */
    public function participant(): BelongsTo
    {
        return $this->belongsTo(BookingFamilyMember::class, 'booking_family_member_id');
    }
}
