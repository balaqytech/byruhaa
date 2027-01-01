<?php

namespace App\Modules\Store\Mcp\Tools;

use App\Modules\Store\Mcp\StoreWriteTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsDestructive]
#[IsReadOnly(false)]
class CreateStoreProductOption extends StoreWriteTool
{
    protected string $name = 'create_store_product_option';

    protected string $description = 'Create an additional variant with zero initial stock; no default switch or stock mutation.';

    protected array $permissions = ['Update:Product'];

    protected function argumentsSchema(JsonSchema $schema): array
    {
        return ['slug' => $schema->string()->required()->max(255), 'name' => $schema->string()->required()->max(255), 'sku' => $schema->string()->required()->max(255), 'price_baisa' => $schema->integer()->required()->min(1)->max(2147483647), 'member_price_baisa' => $schema->integer()->min(1)->max(2147483647), 'tracks_inventory' => $schema->boolean(), 'is_available' => $schema->boolean(), 'sort_order' => $schema->integer()->min(0)->max(1000000)];
    }

    protected function rules(): array
    {
        return ['slug' => ['required', 'string', 'max:255'], 'name' => ['required', 'string', 'max:255'], 'sku' => ['required', 'string', 'max:255', 'unique:store_product_options,sku'], 'price_baisa' => ['required', 'integer', 'min:1', 'max:2147483647'], 'member_price_baisa' => ['nullable', 'integer', 'min:1', 'max:2147483647'], 'tracks_inventory' => ['boolean'], 'is_available' => ['boolean'], 'sort_order' => ['integer', 'min:0', 'max:1000000']];
    }
}
