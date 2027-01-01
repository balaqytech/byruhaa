<?php

namespace App\Modules\Store\Mcp\Tools;

use App\Modules\Store\Mcp\StoreWriteTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsDestructive]
#[IsReadOnly(false)]
class UpdateStoreCategory extends StoreWriteTool
{
    protected string $name = 'update_store_category';

    protected string $description = 'Update one category by ID, including activation; no deletion.';

    protected array $permissions = ['Update:Category'];

    protected function argumentsSchema(JsonSchema $schema): array
    {
        return ['category_id' => $schema->integer()->required()->min(1), 'name' => $schema->string()->max(255), 'short_name' => $schema->string()->max(255), 'description' => $schema->string()->max(500), 'sort_order' => $schema->integer()->min(0)->max(1000000), 'is_active' => $schema->boolean()];
    }

    protected function rules(): array
    {
        return ['category_id' => ['required', 'integer', 'min:1'], 'name' => ['filled', 'string', 'max:255'], 'short_name' => ['nullable', 'string', 'max:255'], 'description' => ['nullable', 'string', 'max:500'], 'sort_order' => ['integer', 'min:0', 'max:1000000'], 'is_active' => ['boolean']];
    }
}
