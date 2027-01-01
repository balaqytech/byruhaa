<?php

namespace App\Modules\Events\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsDestructive]
#[IsReadOnly(false)]
class UpdateEventPriceTier extends ManagementWriteTool
{
    protected string $name = 'update_event_price_tier';

    protected string $description = 'Apply a change to an event price tier; use is_active=false instead of deleting historical tiers.';

    protected function argumentsSchema(JsonSchema $schema): array
    {
        return ['slug' => $schema->string()->required(), 'tier_id' => $schema->integer()->required(), 'name' => $schema->string(), 'position' => $schema->integer(), 'seat_capacity' => $schema->integer(), 'price_baisa' => $schema->integer(), 'is_active' => $schema->boolean()];
    }
}
