<?php

namespace App\Modules\Events\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsDestructive]
#[IsReadOnly(false)]
class CreateEventPriceTier extends ManagementWriteTool
{
    protected string $name = 'create_event_price_tier';

    protected string $description = 'Create a price tier on an event. Uses Update:Event; price is in baisa.';

    protected function argumentsSchema(JsonSchema $schema): array
    {
        return ['slug' => $schema->string()->required(), 'name' => $schema->string()->required(), 'position' => $schema->integer()->required(), 'seat_capacity' => $schema->integer()->required(), 'price_baisa' => $schema->integer()->required(), 'is_active' => $schema->boolean()];
    }
}
