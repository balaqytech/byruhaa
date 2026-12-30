<?php

namespace App\Modules\Events\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsDestructive]
#[IsReadOnly(false)]
class CreateEvent extends ManagementWriteTool
{
    protected string $name = 'create_event';

    protected string $description = 'Create a new draft event (OMR, registration closed).';

    public function schema(JsonSchema $schema): array
    {
        return ['slug' => $schema->string()->required(), 'name' => $schema->string()->required(), 'type' => $schema->string()->enum(['trip', 'camp', 'festival'])->required(), 'minimum_age' => $schema->integer()->required(), 'maximum_age' => $schema->integer()->required(), 'seat_capacity' => $schema->integer()->required(), 'price_baisa' => $schema->integer()->required(), 'location' => $schema->string(), 'starts_at' => $schema->string(), 'ends_at' => $schema->string(), 'subtitle' => $schema->string(), 'excerpt' => $schema->string(), 'schedule_text' => $schema->string(), 'requires_contract' => $schema->boolean(), 'booking_approval_mode' => $schema->string()->enum(['manual', 'auto'])];
    }
}
