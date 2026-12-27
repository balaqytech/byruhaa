<?php

namespace App\Providers;

use App\Modules\Identity\Mcp\StaffMcpClient;
use DateInterval;
use Illuminate\Http\Response;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Passport;

class StaffMcpServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        Passport::ignoreRoutes();
    }

    public function boot(): void
    {
        config(['passport.guard' => 'web']);
        Passport::tokensCan([StaffMcpClient::SCOPE => 'Access Byruha events, bookings and store operations according to existing employee permissions']);
        Passport::setDefaultScope([StaffMcpClient::SCOPE]);
        Passport::tokensExpireIn(new DateInterval('PT15M'));
        Passport::refreshTokensExpireIn(new DateInterval('P14D'));
        Passport::authorizationView(function (array $parameters): Response {
            session()->put('staff_mcp.consent_user', $parameters['user']->getAuthIdentifier());

            return response()->view('staff-mcp.authorize', $parameters, headers: ['Cache-Control' => 'no-store']);
        });

        $this->loadRoutesFrom(base_path('routes/staff-mcp.php'));
    }
}
