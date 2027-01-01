<?php

namespace App\Modules\Events\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsDestructive]
#[IsReadOnly(false)]
class UpdateEventDiscount extends ManagementWriteTool
{
    protected string $name = 'update_event_discount';

    protected string $description = 'Apply edits to one discount belonging to the specified event. Set is_active false to deactivate. Existing bookings keep their prices.';

    protected function argumentsSchema(JsonSchema $schema): array
    {
        return ['slug' => $schema->string()->required(), 'discount_id' => $schema->integer()->required(), 'name' => $schema->string(), 'amount_baisa' => $schema->integer(), 'starts_at' => $schema->string(), 'ends_at' => $schema->string(), 'minimum_family_members' => $schema->integer(), 'maximum_family_members' => $schema->integer(), 'is_active' => $schema->boolean()];
    }
}
