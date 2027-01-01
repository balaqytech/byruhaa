<?php

namespace App\Modules\Identity\Mcp;

use App\Modules\Identity\Models\User;
use App\Support\Mcp\StaffMcpOutputSchemas;
use App\Support\Mcp\StaffMcpTelemetry;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\Validator;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Throwable;

abstract class StaffReadTool extends Tool
{
    protected string $permission;

    public function shouldRegister(): bool
    {
        $staff = auth()->user();

        return $staff instanceof User && $this->canRead($staff);
    }

    public function outputSchema(JsonSchema $schema): array
    {
        return StaffMcpOutputSchemas::forTool($this->name(), $schema);
    }

    final public function handle(Request $request): Response|ResponseFactory
    {
        $staff = $request->user();
        $log = new StaffMcpTelemetry($this->name(), $staff instanceof User ? $staff : null);
        $outcome = 'error';

        try {
            abort_unless($staff instanceof User && ($staff = $staff->fresh()) instanceof User && $this->canRead($staff), 403);
            $rules = $this->rules();
            abort_if(array_diff(array_keys($request->all()), array_keys($rules)) !== [], 422, 'Unknown or unsupported field.');
            $arguments = Validator::make($request->all(), $rules)->validate();
            $result = $this->read($arguments);
            abort_if($result === null, 404);
            $outcome = 'success';

            return Response::structured($result);
        } catch (Throwable $exception) {
            return $log->error($exception, $outcome);
        } finally {
            $log->finish($outcome);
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
