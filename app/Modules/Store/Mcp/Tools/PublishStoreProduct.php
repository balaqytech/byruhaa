<?php

namespace App\Modules\Store\Mcp\Tools;

use App\Modules\Store\Mcp\StoreWriteTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsDestructive]
#[IsReadOnly(false)]
class PublishStoreProduct extends StoreWriteTool
{
    protected string $name = 'publish_store_product';

    protected string $description = 'Publish one product using existing category/default option/price safeguards.';

    protected array $permissions = ['Update:Product'];

    protected function argumentsSchema(JsonSchema $schema): array
    {
        return ['slug' => $schema->string()->required()->max(255)];
    }

    protected function rules(): array
    {
        return ['slug' => ['required', 'string', 'max:255']];
    }
}
