<?php

namespace App\Modules\Events\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

class EventAddonRule extends Model
{
    protected $fillable = ['event_addon_id', 'related_event_addon_id', 'type'];

    protected static function booted(): void
    {
        static::saving(function (EventAddonRule $rule): void {
            $addon = EventAddon::query()->findOrFail($rule->event_addon_id);
            $related = EventAddon::query()->findOrFail($rule->related_event_addon_id);
            if ($addon->event_id !== $related->event_id || $addon->id === $related->id || ! in_array($rule->type, ['requires', 'excludes'], true)) {
                throw ValidationException::withMessages(['rules' => 'Invalid event add-on constraint.']);
            }
        });
    }

    /** @return BelongsTo<EventAddon, $this> */
    public function addon(): BelongsTo
    {
        return $this->belongsTo(EventAddon::class, 'event_addon_id');
    }

    /** @return BelongsTo<EventAddon, $this> */
    public function relatedAddon(): BelongsTo
    {
        return $this->belongsTo(EventAddon::class, 'related_event_addon_id');
    }
}
