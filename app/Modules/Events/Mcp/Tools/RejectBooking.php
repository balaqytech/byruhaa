<?php

namespace App\Modules\Events\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsDestructive]
#[IsReadOnly(false)]
class RejectBooking extends ManagementWriteTool
{
    protected string $name = 'reject_booking';

    protected string $description = 'Reject one pending booking. Requires a reason.';

    protected function argumentsSchema(JsonSchema $schema): array
    {
        return ['reference' => $schema->string()->required(), 'reason' => $schema->string()->required()];
    }
}
