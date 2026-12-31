<?php

namespace App\Modules\Events\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EventAddonCart extends Model
{
    protected $fillable = ['booking_id', 'revision'];

    protected $attributes = ['revision' => 0];

    protected function casts(): array
    {
        return ['revision' => 'integer'];
    }

    /** @return BelongsTo<Booking, $this> */
    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    /** @return HasMany<EventAddonCartLine, $this> */
    public function lines(): HasMany
    {
        return $this->hasMany(EventAddonCartLine::class);
    }
}
