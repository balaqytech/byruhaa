<?php

namespace App\Modules\Events\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsDestructive]
#[IsReadOnly(false)]
class UpdateEventPaymentPlan extends ManagementWriteTool
{
    protected string $name = 'update_event_payment_plan';

    protected string $description = 'Apply a change to an event payment plan. Existing booking installments are not modified.';

    protected function argumentsSchema(JsonSchema $schema): array
    {
        return ['slug' => $schema->string()->required(), 'plan_id' => $schema->integer()->required(), 'name' => $schema->string(), 'is_active' => $schema->boolean(), 'installments' => $schema->array()->items($schema->object(['name' => $schema->string(), 'sequence' => $schema->integer()->required(), 'percentage' => $schema->integer()->required(), 'due_date' => $schema->string()->required()]))];
    }
}
