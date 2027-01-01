<?php

namespace App\Modules\Events\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsDestructive]
#[IsReadOnly(false)]
class CreateEventCoupon extends ManagementWriteTool
{
    protected string $name = 'create_event_coupon';

    protected string $description = 'Create an event coupon, either fixed baisa per member or percentage basis points (10000 = 100%).';

    protected function argumentsSchema(JsonSchema $schema): array
    {
        return ['slug' => $schema->string()->required(), 'code' => $schema->string()->required(), 'name' => $schema->string()->required(), 'type' => $schema->string()->enum(['fixed_amount_per_member', 'percentage_per_member'])->required(), 'amount_baisa' => $schema->integer(), 'percentage_basis_points' => $schema->integer(), 'expires_at' => $schema->string()->required(), 'minimum_family_members' => $schema->integer(), 'maximum_family_members' => $schema->integer(), 'maximum_uses' => $schema->integer(), 'maximum_uses_per_customer' => $schema->integer(), 'is_active' => $schema->boolean()];
    }
}
