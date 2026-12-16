<?php

namespace App\Modules\Identity\Http\Middleware;

use App\Modules\Identity\Mcp\StaffMcpClient;
use App\Modules\Identity\Models\User;
use Closure;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Laravel\Passport\Passport;
use Symfony\Component\HttpFoundation\Response;

class AuthorizeStaffMcpConsent
{
    public function __construct(private StaffMcpClient $client) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $staff = $request->user('web');
        abort_unless($staff instanceof User && $staff->canAccessPanel(Filament::getPanel('admin')), 403);

        $session = $request->session();

        if ($request->isMethod('GET')) {
            return $next($request);
        }

        abort_unless($session->pull('staff_mcp.consent_user') === $staff->getKey(), 403);

        return Passport::client()->getConnection()->transaction(function () use ($request, $next): Response {
            abort_unless($this->client->query()->lockForUpdate()->first() !== null, 403);

            return $next($request);
        });
    }
}
