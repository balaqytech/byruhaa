<?php

namespace App\Modules\Store\Mcp\Tools;

use App\Modules\Store\Mcp\StoreWriteTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsDestructive]
#[IsReadOnly(false)]
class CreateStoreCategory extends StoreWriteTool
{
    protected string $name = 'create_store_category';

    protected string $description = 'Create a store category; no media is uploaded.';

    protected array $permissions = ['Create:Category'];

    protected function argumentsSchema(JsonSchema $schema): array
    {
        return ['slug' => $schema->string()->required()->max(255), 'name' => $schema->string()->required()->max(255), 'short_name' => $schema->string()->max(255), 'description' => $schema->string()->max(500), 'sort_order' => $schema->integer()->min(0)->max(1000000), 'is_active' => $schema->boolean()];
    }

    protected function rules(): array
    {
        return ['slug' => ['required', 'string', 'max:255', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', 'unique:store_categories,slug'], 'name' => ['required', 'string', 'max:255'], 'short_name' => ['nullable', 'string', 'max:255'], 'description' => ['nullable', 'string', 'max:500'], 'sort_order' => ['integer', 'min:0', 'max:1000000'], 'is_active' => ['boolean']];
    }
}
