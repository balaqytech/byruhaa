<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Identity\Mcp\StaffMcpClient;
use App\Modules\Identity\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;
use Laravel\Passport\Passport;
use Laravel\Passport\Token;

class StaffMcpConnectionController
{
    public function __construct(private StaffMcpClient $client) {}

    public function show(Request $request): View
    {
        $staff = $request->user('web');
        abort_unless($staff instanceof User, 403);

        $client = $this->client->query()->first();
        $connected = $client?->tokens()
            ->where('user_id', $staff->getKey())
            ->where('revoked', false)
            ->where(fn (Builder $query) => $query
                ->where('expires_at', '>', now())
                ->orWhereHas('refreshToken', fn (Builder $refresh) => $refresh
                    ->where('revoked', false)->where('expires_at', '>', now())))
            ->exists() ?? false;

        return view('staff-mcp.connection', ['connected' => $connected]);
    }

    public function destroy(Request $request): RedirectResponse
    {
        $staff = $request->user('web');
        abort_unless($staff instanceof User, 403);

        Passport::client()->getConnection()->transaction(function () use ($staff): void {
            $client = $this->client->query()->lockForUpdate()->first();

            if ($client === null) {
                return;
            }

            /** @var Builder<Token> $tokens */
            $tokens = $client->tokens()->getQuery()->where('user_id', $staff->getKey());

            Passport::refreshToken()->newQuery()
                ->whereIn('access_token_id', (clone $tokens)->select('id'))
                ->update(['revoked' => true]);

            $tokens->update(['revoked' => true]);
            $client->authCodes()->where('user_id', $staff->getKey())->update(['revoked' => true]);
        });

        Log::info('staff_mcp.disconnected', ['staff_id' => $staff->getKey()]);

        return to_route('staff-mcp.connection');
    }
}
