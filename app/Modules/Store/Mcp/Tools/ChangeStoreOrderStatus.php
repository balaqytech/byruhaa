<?php

namespace App\Modules\Store\Mcp\Tools;

use App\Modules\Store\Mcp\StoreWriteTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsDestructive]
#[IsReadOnly(false)]
class ChangeStoreOrderStatus extends StoreWriteTool
{
    protected string $name = 'change_store_order_status';

    protected string $description = 'Change order status by exact reference and expected prior state. No payment confirmation, expiry, refund or scheduled preparation.';

    protected array $permissions = ['Update:Order'];

    protected function argumentsSchema(JsonSchema $schema): array
    {
        return ['reference' => $schema->string()->required()->max(100), 'expected_status' => $schema->string()->required()->max(60), 'status' => $schema->string()->enum(['accepted', 'preparing', 'ready_for_pickup', 'completed', 'cancelled', 'rejected'])->required(), 'note' => $schema->string()->max(500)];
    }

    protected function rules(): array
    {
        return ['reference' => ['required', 'string', 'max:100'], 'expected_status' => ['required', 'string', 'max:60'], 'status' => ['required', 'string', 'in:accepted,preparing,ready_for_pickup,completed,cancelled,rejected'], 'note' => ['nullable', 'string', 'max:500']];
    }
}
