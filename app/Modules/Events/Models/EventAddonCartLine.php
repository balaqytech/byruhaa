<?php

namespace App\Modules\Events\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EventAddonCartLine extends Model
{
    protected $fillable = ['event_addon_cart_id', 'booking_family_member_id', 'event_addon_id'];

    /** @return BelongsTo<EventAddonCart, $this> */
    public function cart(): BelongsTo
    {
        return $this->belongsTo(EventAddonCart::class, 'event_addon_cart_id');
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
