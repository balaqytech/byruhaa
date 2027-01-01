<?php

namespace App\Modules\Store\Mcp\Tools;

use App\Modules\Store\Mcp\StoreWriteTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsDestructive]
#[IsReadOnly(false)]
class UpdateStoreProductOption extends StoreWriteTool
{
    protected string $name = 'update_store_product_option';

    protected string $description = 'Update one variant of the specified product; no direct inventory quantity or default switch.';

    protected array $permissions = ['Update:Product'];

    protected function argumentsSchema(JsonSchema $schema): array
    {
        return ['slug' => $schema->string()->required()->max(255), 'option_id' => $schema->integer()->required()->min(1), 'name' => $schema->string()->max(255), 'price_baisa' => $schema->integer()->min(1)->max(2147483647), 'member_price_baisa' => $schema->integer()->min(1)->max(2147483647), 'is_available' => $schema->boolean(), 'sort_order' => $schema->integer()->min(0)->max(1000000)];
    }

    protected function rules(): array
    {
        return ['slug' => ['required', 'string', 'max:255'], 'option_id' => ['required', 'integer', 'min:1'], 'name' => ['filled', 'string', 'max:255'], 'price_baisa' => ['integer', 'min:1', 'max:2147483647'], 'member_price_baisa' => ['nullable', 'integer', 'min:1', 'max:2147483647'], 'is_available' => ['boolean'], 'sort_order' => ['integer', 'min:0', 'max:1000000']];
    }
}
