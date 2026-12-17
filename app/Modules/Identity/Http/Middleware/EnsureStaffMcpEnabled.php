<?php

namespace App\Modules\Identity\Http\Middleware;

use App\Modules\Identity\Mcp\StaffMcpClient;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureStaffMcpEnabled
{
    public function __construct(private StaffMcpClient $client) {}

    /** @param Closure(Request): Response $next */
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($this->client->enabled() && $request->isSecure(), 404);

        return $next($request);
    }
}
