<?php

namespace App\Modules\Events\Mcp\Tools;

use App\Modules\Events\Services\McpBookingApproval;
use App\Modules\Identity\Models\User;
use App\Support\Mcp\StaffWriteTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Laravel\Passport\AccessToken;

#[IsDestructive]
#[IsReadOnly(false)]
class ApproveBooking extends StaffWriteTool
{
    protected string $name = 'approve_booking';

    protected string $description = 'Approve one pending booking by reference. Approval generates attendee contracts and may send a notification.';

    public function __construct(private McpBookingApproval $approval) {}

    protected function allowed(User $staff): bool
    {
        return $this->approval->allowed($staff);
    }

    protected function argumentsSchema(JsonSchema $schema): array
    {
        return ['reference' => $schema->string()->max(100)->required()];
    }

    /** @param AccessToken<mixed> $token */
    protected function perform(User $staff, AccessToken $token, array $arguments, ?string $revision): array
    {
        abort_if(array_diff(array_keys($arguments), ['reference']) !== [], 422, 'Unknown or unsupported field.');
        $data = Validator::make($arguments, ['reference' => ['required', 'string', 'max:100']])->validate();

        return $this->approval->approve($staff, $token->oauth_access_token_id, $data['reference']);
    }
}
