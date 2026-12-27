<?php

namespace App\Modules\Store\Mcp\Tools;

use App\Modules\Store\Mcp\StoreReadTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class GetStoreProduct extends StoreReadTool
{
    protected string $name = 'get_store_product';

    protected string $description = 'Read one store product, variant pricing in baisa and actual available and reserved stock.';

    protected string $permission = 'View:Product';

    public function schema(JsonSchema $schema): array
    {
        return ['slug' => $schema->string()->required()->max(255)];
    }

    protected function rules(): array
    {
        return ['slug' => ['required', 'string', 'max:255']];
    }

    protected function read(array $arguments): ?array
    {
        return $this->queries->product($arguments);
    }
}
