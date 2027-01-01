<?php

namespace App\Modules\Events\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsDestructive]
#[IsReadOnly(false)]
class UpdateEvent extends ManagementWriteTool
{
    protected string $name = 'update_event';

    protected string $description = 'Apply changes to one existing event. Money in integer OMR baisa. Does not cancel events or edit existing contracts.';

    protected function argumentsSchema(JsonSchema $schema): array
    {
        return ['slug' => $schema->string()->required(), 'name' => $schema->string(), 'type' => $schema->string()->enum(['trip', 'camp', 'festival']), 'status' => $schema->string()->enum(['draft', 'published', 'archived']), 'enrollment_status' => $schema->string()->enum(['coming_soon', 'interest_open', 'booking_open', 'booking_closed']), 'minimum_age' => $schema->integer(), 'maximum_age' => $schema->integer(), 'seat_capacity' => $schema->integer(), 'price_baisa' => $schema->integer(), 'location' => $schema->string(), 'starts_at' => $schema->string()->nullable(), 'ends_at' => $schema->string()->nullable(), 'subtitle' => $schema->string(), 'excerpt' => $schema->string(), 'schedule_text' => $schema->string()->nullable(), 'priority' => $schema->integer()->min(0)->max(1000), 'event_date' => $schema->string()->nullable(), 'interest_requires_student' => $schema->boolean(), 'interest_minimum_grade' => $schema->integer()->min(1)->max(12)->nullable(), 'interest_maximum_grade' => $schema->integer()->min(1)->max(12)->nullable(), 'requires_contract' => $schema->boolean()->nullable(), 'booking_approval_mode' => $schema->string()->enum(['manual', 'auto'])];
    }
}
