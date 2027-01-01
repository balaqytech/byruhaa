<?php

namespace App\Modules\Store\Mcp\Tools;

use App\Modules\Store\Mcp\StoreWriteTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsDestructive]
#[IsReadOnly(false)]
class ChangeBaristaOrderStatus extends StoreWriteTool
{
    protected string $name = 'change_barista_order_status';

    protected string $description = 'Accept scheduled orders, start eligible preparation or mark ready; uses existing barista permissions.';

    protected array $permissions = ['View:BaristaBoard', 'Prepare:BaristaOrders'];

    protected function argumentsSchema(JsonSchema $schema): array
    {
        return ['reference' => $schema->string()->required()->max(100), 'expected_status' => $schema->string()->required()->max(60), 'status' => $schema->string()->enum(['accepted', 'preparing', 'ready_for_pickup'])->required()];
    }

    protected function rules(): array
    {
        return ['reference' => ['required', 'string', 'max:100'], 'expected_status' => ['required', 'string', 'max:60'], 'status' => ['required', 'string', 'in:accepted,preparing,ready_for_pickup']];
    }
}
