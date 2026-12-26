<?php

namespace App\Modules\Store\Mcp\Tools;

use App\Modules\Store\Mcp\StoreReadTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class GetStoreOrder extends StoreReadTool
{
    protected string $name = 'get_store_order';

    protected string $description = 'Read one store order by exact reference, including quantities and item prices, without phone, email or payment tokens.';

    protected string $permission = 'View:Order';

    public function schema(JsonSchema $schema): array
    {
        return ['reference' => $schema->string()->required()->max(100)];
    }

    protected function rules(): array
    {
        return ['reference' => ['required', 'string', 'max:100']];
    }

    protected function read(array $arguments): ?array
    {
        return $this->queries->orderDetails($arguments);
    }
}
