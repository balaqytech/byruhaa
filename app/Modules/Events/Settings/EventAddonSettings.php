<?php

namespace App\Modules\Events\Settings;

use Spatie\LaravelSettings\Settings;

class EventAddonSettings extends Settings
{
    public bool $enabled = false;

    public int $checkout_minutes = 45;

    public static function group(): string
    {
        return 'event_addons';
    }
}
