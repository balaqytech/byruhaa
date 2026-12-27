<?php

namespace App\Modules\Store\Mcp\Tools;

use App\Modules\Store\Mcp\StoreReadTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ListPickupOrders extends StoreReadTool
{
    protected string $name = 'list_pickup_orders';

    protected string $description = 'Read ready-for-pickup orders without payment or customer contact details.';

    protected string $permission = 'View:PickupBoard';

    public function schema(JsonSchema $schema): array
    {
        return ['page' => $schema->integer()->min(1)->max(10000), 'per_page' => $schema->integer()->min(1)->max(50)];
    }

    protected function rules(): array
    {
        return ['page' => ['integer', 'min:1', 'max:10000'], 'per_page' => ['integer', 'min:1', 'max:50']];
    }

    protected function read(array $arguments): ?array
    {
        return $this->queries->board($arguments, true);
    }
}
