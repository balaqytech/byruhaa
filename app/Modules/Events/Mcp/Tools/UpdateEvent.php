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

    public function schema(JsonSchema $schema): array
    {
        return ['slug' => $schema->string()->required(), 'name' => $schema->string(), 'type' => $schema->string()->enum(['trip', 'camp', 'festival']), 'status' => $schema->string()->enum(['draft', 'published', 'archived']), 'enrollment_status' => $schema->string()->enum(['coming_soon', 'interest_open', 'booking_open', 'booking_closed']), 'minimum_age' => $schema->integer(), 'maximum_age' => $schema->integer(), 'seat_capacity' => $schema->integer(), 'price_baisa' => $schema->integer(), 'location' => $schema->string(), 'starts_at' => $schema->string(), 'ends_at' => $schema->string(), 'subtitle' => $schema->string(), 'excerpt' => $schema->string(), 'schedule_text' => $schema->string(), 'requires_contract' => $schema->boolean(), 'booking_approval_mode' => $schema->string()->enum(['manual', 'auto'])];
    }
}
