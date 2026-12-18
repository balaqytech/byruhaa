<?php

namespace App\Modules\Events\Mcp\Tools;

use App\Modules\Events\Services\McpBookingApproval;
use App\Modules\Identity\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;
use Laravel\Passport\AccessToken;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

#[IsDestructive]
#[IsReadOnly(false)]
class ApproveBooking extends Tool
{
    protected string $name = 'approve_booking';

    protected string $description = 'Approve one pending booking by reference. Approval generates attendee contracts and may send a notification.';

    public function __construct(private McpBookingApproval $approval) {}

    public function shouldRegister(): bool
    {
        $staff = Auth::user();

        return $staff instanceof User && $this->approval->allowed($staff);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'reference' => $schema->string()->max(100)->required(),
        ];
    }

    public function handle(Request $request): Response|ResponseFactory
    {
        $staff = $request->user();
        $token = $staff instanceof User ? $staff->currentAccessToken() : null;
        $outcome = 'error';

        try {
            abort_unless($staff instanceof User && $token instanceof AccessToken, 403, 'A staff MCP connection is required.');
            $arguments = Validator::make($request->all(), [
                'reference' => ['required', 'string', 'max:100'],
            ])->validate();

            $result = $this->approval->approve($staff, $token->oauth_access_token_id, $arguments['reference']);
            $outcome = 'approved';

            return Response::structured($result);
        } catch (ModelNotFoundException) {
            $outcome = 'not_found';

            return Response::error('Booking not found.');
        } catch (ValidationException $exception) {
            $outcome = 'validation_failed';

            return Response::error($exception->getMessage());
        } catch (HttpExceptionInterface $exception) {
            $outcome = match ($exception->getStatusCode()) {
                403 => 'forbidden',
                404 => 'not_found',
                409 => 'conflict',
                410 => 'expired',
                default => 'error',
            };

            return Response::error($exception->getMessage());
        } finally {
            Log::info('staff_mcp.tool_call', [
                'staff_id' => $staff instanceof User ? $staff->getKey() : null,
                'tool' => $this->name(),
                'outcome' => $outcome,
            ]);
        }
    }
}
