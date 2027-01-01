<?php

namespace App\Modules\Events\Mcp\Tools;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsDestructive]
#[IsReadOnly(false)]
class UpdateEventCoupon extends ManagementWriteTool
{
    protected string $name = 'update_event_coupon';

    protected string $description = 'Apply a change to one event coupon. Deactivate rather than delete; existing booked prices are not rewritten.';

    protected function argumentsSchema(JsonSchema $schema): array
    {
        return ['slug' => $schema->string()->required(), 'coupon_id' => $schema->integer()->required(), 'name' => $schema->string(), 'type' => $schema->string()->enum(['fixed_amount_per_member', 'percentage_per_member']), 'amount_baisa' => $schema->integer(), 'percentage_basis_points' => $schema->integer(), 'expires_at' => $schema->string(), 'minimum_family_members' => $schema->integer(), 'maximum_family_members' => $schema->integer(), 'maximum_uses' => $schema->integer(), 'maximum_uses_per_customer' => $schema->integer(), 'is_active' => $schema->boolean()];
    }
}
