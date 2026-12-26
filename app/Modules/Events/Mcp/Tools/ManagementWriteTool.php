<?php

namespace App\Modules\Events\Mcp\Tools;

use App\Modules\Events\Services\McpEventManagement;
use App\Modules\Identity\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Passport\AccessToken;
use Laravel\Passport\Passport;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

abstract class ManagementWriteTool extends Tool
{
    public function __construct(private McpEventManagement $management) {}

    public function shouldRegister(): bool
    {
        $staff = Auth::user();

        return $staff instanceof User && $this->management->allowed($staff, $this->name());
    }

    final public function handle(Request $request): Response|ResponseFactory
    {
        $staff = $request->user();
        $token = $staff instanceof User ? $staff->currentAccessToken() : null;
        $outcome = 'error';
        $target = [];
        try {
            abort_unless($staff instanceof User && $token instanceof AccessToken, 403, 'A staff MCP connection is required.');
            abort_unless($this->management->allowed($staff, $this->name()), 403, 'Staff permission required.');
            $data = $this->management->validate($this->name(), $request->all());
            $target = array_intersect_key($data, array_flip(['slug', 'reference', 'discount_id', 'tier_id', 'coupon_id', 'plan_id']));
            $before = $this->management->snapshot($this->name(), $data);
            $result = DB::transaction(function () use ($staff, $token, $data, $before): array {
                $activeToken = Passport::token()->newQuery()->whereKey($token->oauth_access_token_id)
                    ->where('user_id', $staff->id)->where('revoked', false)->where('expires_at', '>', now())
                    ->lockForUpdate()->first();
                abort_if($activeToken === null, 410, 'The MCP connection has expired.');

                return $this->management->execute($staff, $this->name(), $data, $before);
            }, attempts: 3);
            $outcome = 'success';

            return Response::structured($result);
        } catch (ModelNotFoundException) {
            $outcome = 'not_found';

            return Response::error('Record not found.');
        } catch (ValidationException|HttpExceptionInterface $exception) {
            $outcome = 'rejected';

            return Response::error($exception->getMessage());
        } finally {
            Log::info('staff_mcp.tool_call', ['staff_id' => $staff instanceof User ? $staff->id : null, 'tool' => $this->name(), 'outcome' => $outcome, 'target' => $target]);
        }
    }
}
