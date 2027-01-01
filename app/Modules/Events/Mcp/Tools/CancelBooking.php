<?php

namespace App\Modules\Events\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsDestructive]
#[IsReadOnly(false)]
class CancelBooking extends ManagementWriteTool
{
    protected string $name = 'cancel_booking';

    protected string $description = 'Cancel one approved booking; paid amounts require Finance review, no automatic refund. Pending payments block cancellation.';

    protected function argumentsSchema(JsonSchema $schema): array
    {
        return ['reference' => $schema->string()->required(), 'reason' => $schema->string()->required()];
    }
}
