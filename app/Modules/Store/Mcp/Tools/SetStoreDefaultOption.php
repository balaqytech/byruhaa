<?php

namespace App\Modules\Store\Mcp\Tools;

use App\Modules\Store\Mcp\StoreWriteTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsDestructive]
#[IsReadOnly(false)]
class SetStoreDefaultOption extends StoreWriteTool
{
    protected string $name = 'set_store_default_option';

    protected string $description = 'Set the single default variant for a product.';

    protected array $permissions = ['Update:Product'];

    protected function argumentsSchema(JsonSchema $schema): array
    {
        return ['slug' => $schema->string()->required()->max(255), 'option_id' => $schema->integer()->required()->min(1)];
    }

    protected function rules(): array
    {
        return ['slug' => ['required', 'string', 'max:255'], 'option_id' => ['required', 'integer', 'min:1']];
    }
}
