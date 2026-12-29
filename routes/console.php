<?php

use App\Modules\Identity\Mcp\StaffMcpClient;
use App\Modules\Identity\Models\CustomerMagicLink;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Passport;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('mcp:register-claude', function (StaffMcpClient $connector, ClientRepository $clients): int {
    if (parse_url($connector->issuer(), PHP_URL_SCHEME) !== 'https') {
        $this->error('Set APP_URL to the canonical HTTPS URL before registering Claude.');

        return 1;
    }

    $client = Passport::client()->getConnection()->transaction(function () use ($connector, $clients) {
        $existing = Passport::client()->newQuery()->where('mcp_resource', $connector->resource())->first();

        if ($existing !== null) {
            return $existing;
        }

        $client = $clients->createAuthorizationCodeGrantClient('Claude', [StaffMcpClient::CLAUDE_CALLBACK], confidential: false);
        $client->forceFill(['provider' => 'users', 'mcp_resource' => $connector->resource()])->save();

        return $client;
    });

    if ($client->revoked) {
        $this->error('The Claude client for this resource has been revoked.');

        return 1;
    }

    $this->line('Client ID: '.$client->getKey());

    return 0;
})->purpose('Register the public Claude OAuth client for the Byruha staff MCP server');

Schedule::command('payments:reconcile-thawani')
    ->everyFiveMinutes()
    ->withoutOverlapping();

Schedule::command('wallets:reconcile')
    ->dailyAt('01:00')
    ->withoutOverlapping();

Schedule::command('seats:release-expired-holds')
    ->everyMinute()
    ->withoutOverlapping();

Schedule::command('app:expire-store-orders')
    ->everyMinute()
    ->withoutOverlapping();

Schedule::command('uchat:webhooks:dispatch-pending')->everyMinute()->withoutOverlapping();

Schedule::command('model:prune', ['--model' => [CustomerMagicLink::class]])->daily()->withoutOverlapping();
