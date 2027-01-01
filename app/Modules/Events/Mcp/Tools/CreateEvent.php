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

    protected function argumentsSchema(JsonSchema $schema): array
    {
        return ['slug' => $schema->string()->required(), 'name' => $schema->string()->required(), 'type' => $schema->string()->enum(['trip', 'camp', 'festival'])->required(), 'minimum_age' => $schema->integer()->required(), 'maximum_age' => $schema->integer()->required(), 'seat_capacity' => $schema->integer()->required(), 'price_baisa' => $schema->integer()->required(), 'location' => $schema->string(), 'starts_at' => $schema->string()->nullable(), 'ends_at' => $schema->string()->nullable(), 'subtitle' => $schema->string(), 'excerpt' => $schema->string(), 'schedule_text' => $schema->string()->nullable(), 'priority' => $schema->integer()->min(0)->max(1000), 'event_date' => $schema->string()->nullable(), 'interest_requires_student' => $schema->boolean(), 'interest_minimum_grade' => $schema->integer()->min(1)->max(12)->nullable(), 'interest_maximum_grade' => $schema->integer()->min(1)->max(12)->nullable(), 'requires_contract' => $schema->boolean()->nullable(), 'booking_approval_mode' => $schema->string()->enum(['manual', 'auto'])];
    }
}
