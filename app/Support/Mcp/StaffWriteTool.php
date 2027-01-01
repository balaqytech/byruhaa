<?php

namespace App\Support\Mcp;

use App\Modules\Identity\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Tool;
use Laravel\Passport\AccessToken;
use Throwable;

abstract class StaffWriteTool extends Tool
{
    /** @return array<string, mixed> */
    abstract protected function argumentsSchema(JsonSchema $schema): array;

    abstract protected function allowed(User $staff): bool;

    /**
     * @param  AccessToken<mixed>  $token
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    abstract protected function perform(User $staff, AccessToken $token, array $arguments, ?string $revision): array;

    public function schema(JsonSchema $schema): array
    {
        $fields = $this->argumentsSchema($schema);
        $fields['request_key'] = $schema->string()->min(8)->max(128)->required(StaffMcpWriteOperation::keyRequired($this->name()))
            ->description('Unique key for this logical write; resend exactly the same key and arguments if its response is lost.');
        if (StaffMcpWriteOperation::supportsRevision($this->name())) {
            $fields['expected_revision'] = $schema->string()->min(64)->max(64)
                ->description('Opaque revision returned by the corresponding authorized record read. Read again if it conflicts.');
        }

        return $fields;
    }

    public function outputSchema(JsonSchema $schema): array
    {
        return StaffMcpOutputSchemas::forTool($this->name(), $schema);
    }

    public function shouldRegister(): bool
    {
        $staff = auth()->user();

        return $staff instanceof User && $this->allowed($staff);
    }

    final public function handle(Request $request): Response|ResponseFactory
    {
        $staff = $request->user();
        $token = $staff instanceof User ? $staff->currentAccessToken() : null;
        $log = new StaffMcpTelemetry($this->name(), $staff instanceof User ? $staff : null);
        $outcome = 'error';
        try {
            abort_unless($staff instanceof User && $token instanceof AccessToken && $this->allowed($staff), 403, 'Staff permission required.');
            $receipt = app(StaffMcpWriteOperation::class)->execute(
                $staff, $token, $this->name(), $request->all(), $this->allowed(...),
                fn (User $actor, array $arguments, ?string $revision): array => $this->perform($actor, $token, $arguments, $revision),
            );
            $outcome = $receipt['replayed'] ? 'replayed' : 'success';

            return Response::structured($receipt['result']);
        } catch (Throwable $exception) {
            return $log->error($exception, $outcome);
        } finally {
            $log->finish($outcome);
        }
    }
}
