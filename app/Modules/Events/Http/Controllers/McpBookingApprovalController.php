<?php

namespace App\Modules\Events\Http\Controllers;

use App\Modules\Events\Services\McpBookingApproval;
use App\Modules\Identity\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class McpBookingApprovalController
{
    public function __construct(private McpBookingApproval $approval) {}

    public function show(Request $request, string $confirmation): Response
    {
        $staff = $request->user('web');
        abort_unless($staff instanceof User, 403);

        return response()->view('staff-mcp.confirm-booking', [
            'confirmation' => $confirmation,
            'booking' => $this->approval->preview($staff, $confirmation),
        ], headers: [
            'Cache-Control' => 'no-store',
            'Content-Security-Policy' => "frame-ancestors 'none'",
            'Referrer-Policy' => 'no-referrer',
        ]);
    }

    public function store(Request $request, string $confirmation): RedirectResponse
    {
        $staff = $request->user('web');
        abort_unless($staff instanceof User, 403);

        $this->approval->confirm($staff, $confirmation);

        return to_route('staff-mcp.booking-approval.show', ['confirmation' => $confirmation]);
    }
}
