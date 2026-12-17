<?php

namespace App\Modules\Identity\Mcp;

use Illuminate\Database\Eloquent\Builder;
use Laravel\Passport\Client;
use Laravel\Passport\Passport;

class StaffMcpClient
{
    public const string SCOPE = 'mcp:use';

    public const string RESOURCE_PATH = '/mcp/staff';

    public const string METADATA_PATH = '/.well-known/oauth-protected-resource/mcp/staff';

    public const string AUTHORIZE_PATH = '/admin/mcp/oauth/authorize';

    public const string TOKEN_PATH = '/oauth/staff-mcp/token';

    public const string CLAUDE_CALLBACK = 'https://claude.ai/api/mcp/auth_callback';

    public function issuer(): string
    {
        return rtrim(config('app.url'), '/');
    }

    public function resource(): string
    {
        return $this->issuer().self::RESOURCE_PATH;
    }

    public function enabled(): bool
    {
        return config('staff-mcp.enabled') && parse_url($this->issuer(), PHP_URL_SCHEME) === 'https';
    }

    /** @return Builder<Client> */
    public function query(): Builder
    {
        return Passport::client()->newQuery()
            ->where('mcp_resource', $this->resource())
            ->where('revoked', false);
    }
}
