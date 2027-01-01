<?php

namespace App\Modules\Events\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsDestructive]
#[IsReadOnly(false)]
class CreateEventDiscount extends ManagementWriteTool
{
    protected string $name = 'create_event_discount';

    protected string $description = 'Create an event-specific fixed discount per participant in baisa.';

    protected function argumentsSchema(JsonSchema $schema): array
    {
        return ['slug' => $schema->string()->required(), 'name' => $schema->string()->required(), 'amount_baisa' => $schema->integer()->required(), 'starts_at' => $schema->string(), 'ends_at' => $schema->string(), 'minimum_family_members' => $schema->integer(), 'maximum_family_members' => $schema->integer(), 'is_active' => $schema->boolean()];
    }
}
