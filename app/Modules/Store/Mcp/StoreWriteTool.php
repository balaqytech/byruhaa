<?php

namespace App\Modules\Store\Mcp;

use App\Modules\Identity\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Passport\AccessToken;
use Laravel\Passport\Passport;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

abstract class StoreWriteTool extends Tool
{
    /** @var list<string> */
    protected array $permissions;

    public function __construct(private StoreMcpManagement $management) {}

    /** @return array<string,list<mixed>> */
    abstract protected function rules(): array;

    public function shouldRegister(): bool
    {
        $staff = Auth::user();

        return $staff instanceof User && $this->management->allowed($staff, $this->permissions);
    }

    final public function handle(Request $request): Response|ResponseFactory
    {
        $staff = $request->user();
        $token = $staff instanceof User ? $staff->currentAccessToken() : null;
        $outcome = 'error';
        $target = [];
        try {
            abort_unless($staff instanceof User && $token instanceof AccessToken && $this->management->allowed($staff, $this->permissions), 403, 'Staff permission required.');
            $rules = $this->rules();
            abort_if(array_diff(array_keys($request->all()), array_keys($rules)) !== [], 422, 'Unknown or unsupported field.');
            $data = Validator::make($request->all(), $rules)->validate();
            $target = array_intersect_key($data, array_flip(['slug', 'category_id', 'option_id', 'reference']));
            $result = DB::transaction(function () use ($staff, $token, $data): array {
                $activeToken = Passport::token()->newQuery()->whereKey($token->oauth_access_token_id)->where('user_id', $staff->id)
                    ->where('revoked', false)->where('expires_at', '>', now())->lockForUpdate()->first();
                abort_if($activeToken === null, 410, 'The MCP connection has expired.');
                $currentStaff = $staff->fresh();
                abort_unless($currentStaff instanceof User && $this->management->allowed($currentStaff, $this->permissions), 403, 'Staff permission required.');

                return $this->management->execute($staff, $this->name(), $data);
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
