<?php

namespace App\Modules\Store\Mcp\Tools;

use App\Modules\Store\Mcp\StoreReadTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ListStoreProducts extends StoreReadTool
{
    protected string $name = 'list_store_products';

    protected string $description = 'List store products, optionally filter by status, category and name.';

    protected string $permission = 'ViewAny:Product';

    public function schema(JsonSchema $schema): array
    {
        return ['search' => $schema->string()->max(255), 'status' => $schema->string()->enum(['draft', 'active', 'archived']), 'category_id' => $schema->integer()->min(1), 'page' => $schema->integer()->min(1)->max(10000), 'per_page' => $schema->integer()->min(1)->max(50)];
    }

    protected function rules(): array
    {
        return ['search' => ['string', 'max:255'], 'status' => ['string', 'in:draft,active,archived'], 'category_id' => ['integer', 'min:1'], 'page' => ['integer', 'min:1', 'max:10000'], 'per_page' => ['integer', 'min:1', 'max:50']];
    }

    protected function read(array $arguments): ?array
    {
        return $this->queries->products($arguments);
    }
}
