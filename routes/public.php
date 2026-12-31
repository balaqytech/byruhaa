<?php

use App\Http\Controllers\BlogController;
use App\Http\Controllers\PublicEventInterestController;
use App\Http\Controllers\PublicSiteController;
use App\Http\Controllers\RabbaniyeenInterestController;
use App\Http\Controllers\SitemapController;
use App\Http\Middleware\CaptureAffiliateReferral;
use App\Modules\Content\Http\Controllers\PublicPageController;
use App\Modules\Events\Models\EventAddonOrder;
use App\Modules\Events\Services\EventAddonPayments;
use App\Modules\Finance\Contracts\PaymentService;
use Illuminate\Support\Facades\Route;

Route::get('sitemap.xml', SitemapController::class)->name('sitemap');
Route::get('event-addon-orders/{reference}/payment-result', function (string $reference) {
    $order = EventAddonOrder::query()->where('reference', $reference)->firstOrFail();

    try {
        $verification = app(PaymentService::class)->verifySubject('event_addon_order', $order->reference);
        if ($verification?->status === 'paid') {
            app(EventAddonPayments::class)->confirm($verification);
        }
    } catch (Throwable $exception) {
        report($exception);
    }

    return redirect()->route('customer.bookings.addons', ['reference' => $order->booking->reference]);
})->middleware(['signed', 'throttle:30,1'])->name('event-addon-orders.payment-result');

Route::middleware(CaptureAffiliateReferral::class)->group(function (): void {
    Route::get('/', [PublicSiteController::class, 'home'])->name('home');
    Route::view('national-day-56', 'pages.public.site.national-day-56')->name('national-day-56');
    Route::get('coffee', [PublicSiteController::class, 'coffee'])->name('coffee');
    Route::get('coffee/{slug}', [PublicSiteController::class, 'coffeeProduct'])->name('coffee.product');
    Route::get('events', [PublicSiteController::class, 'events'])->name('events.index');
    Route::get('events/{event:slug}', [PublicSiteController::class, 'event'])->name('events.show');
    Route::post('events/{event:slug}/rabbaniyeen-interest', RabbaniyeenInterestController::class)
        ->middleware('throttle:10,1')
        ->name('events.rabbaniyeen.interests.store');
    Route::post('events/{event:slug}/interest', PublicEventInterestController::class)
        ->middleware(['auth:customer', 'throttle:10,1'])
        ->name('events.interests.store');
    Route::get('about', [PublicSiteController::class, 'about'])->name('about');
    Route::get('contact', [PublicSiteController::class, 'contact'])->name('contact');

    Route::get('policies/{page}', [PublicPageController::class, 'show'])->name('policies.show');

    Route::get('blog', [BlogController::class, 'index'])->name('blog.index');
    Route::get('blog/category/{category:slug}', [BlogController::class, 'category'])->name('blog.category');
    Route::get('blog/{post:slug}', [BlogController::class, 'show'])->name('blog.show');
});
