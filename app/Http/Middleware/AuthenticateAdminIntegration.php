<?php

namespace App\Http\Middleware;

use App\Modules\Identity\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateAdminIntegration
{
    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $secret = config('byruhaa.admin_integration.token');
        $customerSecret = config('byruhaa.uchat.api_token');
        $headers = ['Cache-Control' => 'no-store'];

        if (! config('byruhaa.admin_integration.enabled')
            || ! is_string($secret) || strlen($secret) < 32
            || (is_string($customerSecret) && hash_equals($secret, $customerSecret))) {
            return response()->json(['code' => 'admin_integration_disabled'], 503, $headers);
        }

        $provided = $request->bearerToken();
        if (! is_string($provided) || ! hash_equals($secret, $provided)) {
            return response()->json(['code' => 'admin_integration_unauthorized'], 401, $headers);
        }

        $actor = User::query()->find((int) config('byruhaa.admin_integration.staff_user_id'));
        if (! $actor instanceof User) {
            return response()->json(['code' => 'admin_integration_staff_unavailable'], 503, $headers);
        }

        $request->attributes->set('adminIntegrationStaff', $actor);
        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store');

        return $response;
    }
}
