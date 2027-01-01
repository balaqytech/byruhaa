<?php

namespace App\Support\Mcp;

use App\Modules\Identity\Models\User;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class StaffMcpTelemetry
{
    public readonly string $correlationId;

    private readonly int $started;

    public function __construct(private readonly string $tool, private readonly ?User $actor)
    {
        $this->correlationId = (string) Str::uuid();
        $this->started = hrtime(true);
    }

    public function error(Throwable $exception, string &$outcome): Response
    {
        $outcome = match (true) {
            $exception instanceof ModelNotFoundException => 'not_found',
            $exception instanceof ValidationException => 'invalid_arguments',
            $exception instanceof HttpExceptionInterface => match ($exception->getStatusCode()) {
                403 => 'forbidden',
                404 => 'not_found',
                409 => 'conflict',
                410 => 'expired',
                422 => 'invalid_arguments',
                default => 'error',
            },
            default => 'error',
        };

        $message = match ($outcome) {
            'not_found' => 'The requested record was not found.',
            'forbidden' => 'You do not have permission to use this tool.',
            'error' => 'Byruha could not complete this request.',
            default => $exception->getMessage(),
        };

        return Response::error($message)->withMeta([
            'code' => $outcome,
            'correlation_id' => $this->correlationId,
        ]);
    }

    public function finish(string $outcome): void
    {
        Log::info('staff_mcp.tool_call', [
            'staff_id' => $this->actor?->getKey(),
            'tool' => $this->tool,
            'outcome' => $outcome,
            'source' => 'staff_mcp',
            'correlation_id' => $this->correlationId,
            'duration_ms' => (int) ((hrtime(true) - $this->started) / 1000000),
        ]);
    }
}
