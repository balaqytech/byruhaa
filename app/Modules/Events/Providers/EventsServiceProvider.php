<?php

namespace App\Modules\Events\Providers;

use App\Modules\Events\Listeners\HandleEventAddonPaymentSucceeded;
use App\Modules\Events\Models\Booking;
use App\Modules\Events\Models\EventAddonOrder;
use App\Modules\Finance\Events\PaymentSucceeded;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class EventsServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap Events services.
     */
    public function boot(): void
    {
        Event::listen(PaymentSucceeded::class, HandleEventAddonPaymentSucceeded::class);
        Relation::morphMap([
            'App\\Models\\Booking' => Booking::class,
            'event_addon_order' => EventAddonOrder::class,
        ]);
    }
}
