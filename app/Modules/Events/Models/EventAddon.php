<?php

namespace App\Modules\Events\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EventAddon extends Model
{
    protected $fillable = ['event_id', 'code', 'name', 'description', 'unit_price_baisa', 'currency', 'capacity', 'enabled', 'position'];

    protected $attributes = ['currency' => 'OMR', 'enabled' => false, 'position' => 0];

    protected function casts(): array
    {
        return ['unit_price_baisa' => 'integer', 'capacity' => 'integer', 'enabled' => 'boolean', 'position' => 'integer'];
    }

    /** @return BelongsTo<Event, $this> */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }

    /** @return HasMany<EventAddonRule, $this> */
    public function rules(): HasMany
    {
        return $this->hasMany(EventAddonRule::class);
    }

    /** @return HasMany<EventAddonOrderLine, $this> */
    public function orderLines(): HasMany
    {
        return $this->hasMany(EventAddonOrderLine::class);
    }
}
