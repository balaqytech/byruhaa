<?php

namespace App\Modules\Events\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsDestructive]
#[IsReadOnly(false)]
class CreateEventPaymentPlan extends ManagementWriteTool
{
    protected string $name = 'create_event_payment_plan';

    protected string $description = 'Create a payment plan for future bookings. Installment percentages must sum to 100 and due dates are YYYY-MM-DD.';

    protected function argumentsSchema(JsonSchema $schema): array
    {
        return ['slug' => $schema->string()->required(), 'name' => $schema->string()->required(), 'is_active' => $schema->boolean(), 'installments' => $schema->array()->items($schema->object(['name' => $schema->string(), 'sequence' => $schema->integer()->required(), 'percentage' => $schema->integer()->required(), 'due_date' => $schema->string()->required()]))->required()];
    }
}
