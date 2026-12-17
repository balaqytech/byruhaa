<?php

use App\Modules\Events\Http\Controllers\McpBookingApprovalController;
use App\Modules\Events\Mcp\StaffEventsServer;
use App\Modules\Identity\Http\Controllers\StaffMcpConnectionController;
use App\Modules\Identity\Http\Middleware\AuthenticateStaffMcp;
use App\Modules\Identity\Http\Middleware\AuthorizeStaffMcpConsent;
use App\Modules\Identity\Http\Middleware\EnsureStaffMcpEnabled;
use App\Modules\Identity\Http\Middleware\ValidateStaffMcpGrant;
use App\Modules\Identity\Mcp\StaffMcpClient;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Server\Middleware\AddWwwAuthenticateHeader;
use Laravel\Passport\Http\Controllers\AccessTokenController;
use Laravel\Passport\Http\Controllers\ApproveAuthorizationController;
use Laravel\Passport\Http\Controllers\AuthorizationController;
use Laravel\Passport\Http\Controllers\DenyAuthorizationController;

Route::middleware(EnsureStaffMcpEnabled::class)->group(function (): void {
    Route::get(StaffMcpClient::METADATA_PATH, fn (StaffMcpClient $client) => response()->json([
        'resource' => $client->resource(),
        'authorization_servers' => [$client->issuer()],
        'scopes_supported' => [StaffMcpClient::SCOPE],
    ]))->name('staff-mcp.metadata');

    Route::get('/.well-known/oauth-authorization-server', fn (StaffMcpClient $client) => response()->json([
        'issuer' => $client->issuer(),
        'authorization_endpoint' => $client->issuer().StaffMcpClient::AUTHORIZE_PATH,
        'token_endpoint' => $client->issuer().StaffMcpClient::TOKEN_PATH,
        'response_types_supported' => ['code'],
        'code_challenge_methods_supported' => ['S256'],
        'grant_types_supported' => ['authorization_code', 'refresh_token'],
        'token_endpoint_auth_methods_supported' => ['none'],
        'scopes_supported' => [StaffMcpClient::SCOPE],
    ]))->name('staff-mcp.oauth.metadata');

    Route::post(StaffMcpClient::TOKEN_PATH, [AccessTokenController::class, 'issueToken'])
        ->middleware(['throttle:30,1', ValidateStaffMcpGrant::class])
        ->name('staff-mcp.oauth.token');

    Route::middleware(['web', 'auth:web', 'throttle:30,1'])->group(function (): void {
        Route::middleware(AuthorizeStaffMcpConsent::class)->group(function (): void {
            Route::get(StaffMcpClient::AUTHORIZE_PATH, [AuthorizationController::class, 'authorize'])
                ->middleware(ValidateStaffMcpGrant::class)
                ->name('staff-mcp.oauth.authorize');
            Route::post(StaffMcpClient::AUTHORIZE_PATH, [ApproveAuthorizationController::class, 'approve'])
                ->name('staff-mcp.oauth.approve');
            Route::delete(StaffMcpClient::AUTHORIZE_PATH, [DenyAuthorizationController::class, 'deny'])
                ->name('staff-mcp.oauth.deny');
        });

        Route::get('/admin/mcp/booking-approvals/{confirmation}', [McpBookingApprovalController::class, 'show'])
            ->whereUuid('confirmation')
            ->name('staff-mcp.booking-approval.show');
        Route::post('/admin/mcp/booking-approvals/{confirmation}', [McpBookingApprovalController::class, 'store'])
            ->whereUuid('confirmation')
            ->name('staff-mcp.booking-approval.store');

        Route::get('/admin/mcp/connection', [StaffMcpConnectionController::class, 'show'])
            ->name('staff-mcp.connection');
        Route::delete('/admin/mcp/connection', [StaffMcpConnectionController::class, 'destroy'])
            ->name('staff-mcp.disconnect');
    });

    Route::middleware([AuthenticateStaffMcp::class, 'throttle:120,1'])->group(function (): void {
        Mcp::web(StaffMcpClient::RESOURCE_PATH, StaffEventsServer::class)
            ->withoutMiddleware(AddWwwAuthenticateHeader::class)
            ->name('staff-mcp.tools');
    });
});
