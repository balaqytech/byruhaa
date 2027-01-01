<?php

namespace App\Modules\Store\Mcp\Tools;

use App\Modules\Store\Mcp\StoreWriteTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsDestructive]
#[IsReadOnly(false)]
class UpdateStoreProduct extends StoreWriteTool
{
    protected string $name = 'update_store_product';

    protected string $description = 'Update one product metadata, feature or archive/draft status; publishing is separate. Does not change media.';

    protected array $permissions = ['Update:Product'];

    protected function argumentsSchema(JsonSchema $schema): array
    {
        return ['slug' => $schema->string()->required()->max(255), 'category_id' => $schema->integer()->min(1), 'name' => $schema->string()->max(255), 'description' => $schema->string()->max(500), 'source_name' => $schema->string()->max(255), 'author_name' => $schema->string()->max(255), 'display_tag' => $schema->string()->max(255), 'sort_order' => $schema->integer()->min(0)->max(1000000), 'featured_sort_order' => $schema->integer()->min(0)->max(1000000), 'is_featured' => $schema->boolean(), 'status' => $schema->string()->enum(['draft', 'archived'])];
    }

    protected function rules(): array
    {
        return ['slug' => ['required', 'string', 'max:255'], 'category_id' => ['integer', 'min:1'], 'name' => ['filled', 'string', 'max:255'], 'description' => ['nullable', 'string', 'max:500'], 'source_name' => ['nullable', 'string', 'max:255'], 'author_name' => ['nullable', 'string', 'max:255'], 'display_tag' => ['nullable', 'string', 'max:255'], 'sort_order' => ['integer', 'min:0', 'max:1000000'], 'featured_sort_order' => ['integer', 'min:0', 'max:1000000'], 'is_featured' => ['boolean'], 'status' => ['string', 'in:draft,archived']];
    }
}
