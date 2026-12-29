<?php

namespace App\Modules\Identity\Providers;

use App\Modules\Identity\Actions\Fortify\CreateNewUser;
use App\Modules\Identity\Actions\Fortify\ResetUserPassword;
use App\Modules\Identity\Actions\ManageMinorPosCredential;
use App\Modules\Identity\Contracts\CustomerIdentityResolver;
use App\Modules\Identity\Contracts\CustomerMagicLinkDelivery;
use App\Modules\Identity\Contracts\MinorProfileOrderNotifier;
use App\Modules\Identity\Contracts\MinorProfilePurchasing;
use App\Modules\Identity\Contracts\PosPurchasing;
use App\Modules\Identity\Listeners\RecordPermissionChangeAudit;
use App\Modules\Identity\Models\Customer;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Policies\UserPolicy;
use App\Modules\Identity\Services\MinorProfileOrderNotifierService;
use App\Modules\Identity\Services\MinorProfilePurchaseService;
use App\Modules\Identity\Services\PhoneCustomerIdentityResolver;
use App\Modules\Identity\Services\PhoneNumberNormalizer;
use App\Modules\Identity\Services\UchatMagicLinkDelivery;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View as ViewFacade;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Laravel\Fortify\Fortify;
use Spatie\Permission\Events\PermissionAttachedEvent;
use Spatie\Permission\Events\PermissionDetachedEvent;
use Spatie\Permission\Events\RoleAttachedEvent;
use Spatie\Permission\Events\RoleDetachedEvent;

class IdentityServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap Identity services.
     */
    public function boot(): void
    {
        Gate::policy(User::class, UserPolicy::class);
        $this->registerPermissionAuditListeners();
        $this->registerMinorNotificationViewData();

        Relation::morphMap([
            'App\\Models\\Customer' => Customer::class,
        ]);

        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
        Fortify::createUsersUsing(CreateNewUser::class);

        Fortify::loginView(fn () => view('pages::customer.auth.login'));
        Fortify::confirmPasswordView(fn () => view('pages::customer.auth.confirm-password'));
        Fortify::registerView(fn () => view('pages::customer.auth.register'));
        Fortify::resetPasswordView(fn () => view('pages::customer.auth.reset-password'));
        Fortify::requestPasswordResetLinkView(fn () => view('pages::customer.auth.forgot-password'));

        $phoneNumberNormalizer = $this->app->make(PhoneNumberNormalizer::class);

        Fortify::authenticateUsing(function (Request $request) use ($phoneNumberNormalizer): ?Customer {
            $login = (string) $request->input('login');
            $customer = str_contains($login, '@')
                ? Customer::where('email', $login)->first()
                : Customer::where('phone_number', $phoneNumberNormalizer->normalize($login))->first();

            if ($customer && ! $customer->passwordless_only && Hash::check((string) $request->input('password'), $customer->password)) {
                Auth::guard('minor-profile')->logout();
                $request->session()->forget(['store_cart_token', 'store_checkout_idempotency_keys', 'store_checkout_idempotency_key']);

                return $customer;
            }

            return null;
        });

        RateLimiter::for('two-factor', function (Request $request): Limit {
            return Limit::perMinute(5)->by($request->session()->get('login.id'));
        });

        RateLimiter::for('login', function (Request $request): Limit {
            $throttleKey = Str::transliterate(Str::lower((string) $request->input(Fortify::username())).'|'.$request->ip());

            return Limit::perMinute(5)->by($throttleKey);
        });
    }

    public function register(): void
    {
        $this->app->bind(CustomerIdentityResolver::class, PhoneCustomerIdentityResolver::class);
        $this->app->bind(CustomerMagicLinkDelivery::class, UchatMagicLinkDelivery::class);
        $this->app->bind(MinorProfilePurchasing::class, MinorProfilePurchaseService::class);
        $this->app->bind(PosPurchasing::class, ManageMinorPosCredential::class);
        $this->app->bind(MinorProfileOrderNotifier::class, MinorProfileOrderNotifierService::class);
    }

    protected function registerPermissionAuditListeners(): void
    {
        foreach ([
            PermissionAttachedEvent::class,
            PermissionDetachedEvent::class,
            RoleAttachedEvent::class,
            RoleDetachedEvent::class,
        ] as $event) {
            Event::listen($event, RecordPermissionChangeAudit::class);
        }
    }

    protected function registerMinorNotificationViewData(): void
    {
        ViewFacade::composer('layouts.public', function (View $view): void {
            $profile = Auth::guard('minor-profile')->user();

            $view->with('minorUnreadNotificationsCount', $profile?->unreadNotifications()->count() ?? 0);
        });
    }
}
