<?php

namespace App\Modules\Identity\Mcp;

use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Throwable;

abstract class StaffReadTool extends Tool
{
    protected string $permission;

    final public function handle(Request $request): Response|ResponseFactory
    {
        $staff = $request->user();
        $outcome = 'error';

        try {
            if (! $staff instanceof User || ! $this->canRead($staff)) {
                $outcome = 'forbidden';

                return Response::error('You do not have permission to use this tool.');
            }

            $validator = Validator::make($request->all(), $this->rules());

            if ($validator->fails()) {
                $outcome = 'invalid_arguments';

                return Response::error($validator->errors()->first());
            }

            $result = $this->read($validator->validated());

            if ($result === null) {
                $outcome = 'not_found';

                return Response::error('The requested record was not found.');
            }

            $outcome = 'success';

            return Response::structured($result);
        } catch (Throwable) {
            return Response::error('Byruha could not complete this request.');
        } finally {
            Log::info('staff_mcp.tool_call', [
                'staff_id' => $staff instanceof User ? $staff->getKey() : null,
                'tool' => $this->name(),
                'outcome' => $outcome,
            ]);
        }
    }

    protected function canRead(User $staff): bool
    {
        return config('staff-mcp.enabled') && ($staff->isPanelAdministrator() || $staff->can($this->permission));
    }

    /** @return array<string, list<mixed>> */
    abstract protected function rules(): array;

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>|null
     */
    abstract protected function read(array $arguments): ?array;
}
