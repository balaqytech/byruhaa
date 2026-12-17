<?php

namespace App\Modules\Identity\Http\Middleware;

use App\Modules\Identity\Mcp\StaffMcpClient;
use Closure;
use Illuminate\Http\Request;
use Laravel\Passport\Passport;
use Symfony\Component\HttpFoundation\Response;

class ValidateStaffMcpGrant
{
    public function __construct(private StaffMcpClient $client) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        $authorizing = $request->isMethod('GET');
        $parameters = $authorizing ? $request->query() : $request->request->all();

        if (($parameters['resource'] ?? $this->client->resource()) !== $this->client->resource()) {
            return $this->error('invalid_target');
        }

        if (($parameters['scope'] ?? StaffMcpClient::SCOPE) !== StaffMcpClient::SCOPE) {
            return $this->error('invalid_scope');
        }

        $clientId = $parameters['client_id'] ?? null;

        if (! is_string($clientId) || $request->headers->has('Authorization')) {
            return $this->error('invalid_client');
        }

        if ($authorizing) {
            if (($parameters['response_type'] ?? null) !== 'code'
                || ($parameters['code_challenge_method'] ?? null) !== 'S256'
                || ! is_string($parameters['code_challenge'] ?? null)
                || preg_match('/\A[A-Za-z0-9_-]{43}\z/', $parameters['code_challenge']) !== 1) {
                return $this->error('invalid_request');
            }
        } elseif (! in_array($parameters['grant_type'] ?? null, ['authorization_code', 'refresh_token'], true)) {
            return $this->error('unsupported_grant_type');
        }

        return Passport::client()->getConnection()->transaction(function () use ($request, $next, $clientId): Response {
            if ($this->client->query()->whereKey($clientId)->lockForUpdate()->first() === null) {
                return $this->error('invalid_client');
            }

            return $next($request);
        });
    }

    private function error(string $error): Response
    {
        return response()->json(['error' => $error], 400, ['Cache-Control' => 'no-store']);
    }
}
