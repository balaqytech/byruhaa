<?php

namespace App\Modules\Events\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property Carbon|null $sales_close_at
 * @property Carbon|null $refund_close_at
 * @property int|null $checkout_minutes
 */
class EventAddonPolicy extends Model
{
    protected $fillable = ['event_id', 'enabled', 'sales_close_at', 'refund_close_at', 'checkout_minutes'];

    protected $attributes = ['enabled' => false];

    protected function casts(): array
    {
        return ['enabled' => 'boolean', 'sales_close_at' => 'datetime', 'refund_close_at' => 'datetime', 'checkout_minutes' => 'integer'];
    }

    /** @return BelongsTo<Event, $this> */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }
}
