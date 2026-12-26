<?php

namespace App\Modules\Identity\Http\Middleware;

use App\Modules\Identity\Mcp\StaffMcpClient;
use App\Modules\Identity\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Passport\AccessToken;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateStaffMcp
{
    public function __construct(private StaffMcpClient $client) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $challenge = 'Bearer resource_metadata="'.$this->client->issuer()
            .StaffMcpClient::METADATA_PATH.'", scope="'.StaffMcpClient::SCOPE.'"';
        $staff = $request->bearerToken() ? Auth::guard('staff-mcp')->user() : null;
        $token = $staff instanceof User ? $staff->currentAccessToken() : null;

        if (! $token instanceof AccessToken || ! $this->client->query()->whereKey($token->oauth_client_id)->exists()) {
            return response()->json(['error' => 'invalid_token'], 401, ['WWW-Authenticate' => $challenge]);
        }

        if ($token->oauth_scopes !== [StaffMcpClient::SCOPE]) {
            return response()->json(['error' => 'insufficient_scope'], 403, [
                'WWW-Authenticate' => $challenge.', error="insufficient_scope"',
            ]);
        }

        Auth::shouldUse('staff-mcp');

        // Attribute audited mutations to the authenticated MCP employee, not a browser session.
        $auditGuards = config('audit.user.guards');
        config(['audit.user.guards' => ['staff-mcp']]);
        try {
            return $next($request);
        } finally {
            config(['audit.user.guards' => $auditGuards]);
        }
    }
}
