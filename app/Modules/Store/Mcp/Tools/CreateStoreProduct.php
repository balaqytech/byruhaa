<?php

namespace App\Modules\Store\Mcp\Tools;

use App\Modules\Store\Mcp\StoreWriteTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsDestructive]
#[IsReadOnly(false)]
class CreateStoreProduct extends StoreWriteTool
{
    protected string $name = 'create_store_product';

    protected string $description = 'Create a draft product with one default variant; prices in integer OMR baisa and zero initial stock.';

    protected array $permissions = ['Create:Product'];

    protected function argumentsSchema(JsonSchema $schema): array
    {
        return ['slug' => $schema->string()->required()->max(255), 'category_id' => $schema->integer()->required()->min(1), 'name' => $schema->string()->required()->max(255), 'description' => $schema->string()->max(500), 'option_name' => $schema->string()->required()->max(255), 'sku' => $schema->string()->required()->max(255), 'price_baisa' => $schema->integer()->required()->min(1)->max(2147483647), 'member_price_baisa' => $schema->integer()->min(1)->max(2147483647), 'tracks_inventory' => $schema->boolean()];
    }

    protected function rules(): array
    {
        return ['slug' => ['required', 'string', 'max:255', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', 'unique:store_products,slug'], 'category_id' => ['required', 'integer', 'min:1'], 'name' => ['required', 'string', 'max:255'], 'description' => ['nullable', 'string', 'max:500'], 'option_name' => ['required', 'string', 'max:255'], 'sku' => ['required', 'string', 'max:255', 'unique:store_product_options,sku'], 'price_baisa' => ['required', 'integer', 'min:1', 'max:2147483647'], 'member_price_baisa' => ['nullable', 'integer', 'min:1', 'max:2147483647'], 'tracks_inventory' => ['boolean']];
    }
}
