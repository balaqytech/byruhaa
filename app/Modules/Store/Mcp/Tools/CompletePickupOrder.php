<?php

namespace App\Modules\Store\Mcp\Tools;

use App\Modules\Store\Mcp\StoreWriteTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsDestructive]
#[IsReadOnly(false)]
class CompletePickupOrder extends StoreWriteTool
{
    protected string $name = 'complete_pickup_order';

    protected string $description = 'Complete a ready-for-pickup order only, using existing pickup attendant permissions and completion action.';

    protected array $permissions = ['View:PickupBoard', 'Complete:PickupOrders'];

    protected function argumentsSchema(JsonSchema $schema): array
    {
        return ['reference' => $schema->string()->required()->max(100), 'expected_status' => $schema->string()->enum(['ready_for_pickup'])->required()];
    }

    protected function rules(): array
    {
        return ['reference' => ['required', 'string', 'max:100'], 'expected_status' => ['required', 'string', 'in:ready_for_pickup']];
    }
}
