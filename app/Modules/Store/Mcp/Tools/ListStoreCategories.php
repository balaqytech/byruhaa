<?php

namespace App\Modules\Store\Mcp\Tools;

use App\Modules\Store\Mcp\StoreReadTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ListStoreCategories extends StoreReadTool
{
    protected string $name = 'list_store_categories';

    protected string $description = 'List store categories including inactive categories; bounded page.';

    protected string $permission = 'ViewAny:Category';

    public function schema(JsonSchema $schema): array
    {
        return ['search' => $schema->string()->max(255), 'page' => $schema->integer()->min(1)->max(10000), 'per_page' => $schema->integer()->min(1)->max(50)];
    }

    protected function rules(): array
    {
        return ['search' => ['string', 'max:255'], 'page' => ['integer', 'min:1', 'max:10000'], 'per_page' => ['integer', 'min:1', 'max:50']];
    }

    protected function read(array $arguments): ?array
    {
        return $this->queries->categories($arguments);
    }
}
