<?php

namespace App\Modules\Store\Mcp\Tools;

use App\Modules\Store\Mcp\StoreWriteTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsDestructive]
#[IsReadOnly(false)]
class AdjustStoreStock extends StoreWriteTool
{
    protected string $name = 'adjust_store_stock';

    protected string $description = 'Adjust tracked inventory by signed quantity with reason and expected current stock; creates an audited movement. Never below active reservations.';

    protected array $permissions = ['View:Product', 'Adjust:ProductStock'];

    protected function argumentsSchema(JsonSchema $schema): array
    {
        return ['slug' => $schema->string()->required()->max(255), 'option_id' => $schema->integer()->required()->min(1), 'expected_stock_on_hand' => $schema->integer()->required()->min(0), 'quantity_change' => $schema->integer()->required()->min(-1000000)->max(1000000), 'reason' => $schema->string()->required()->max(255)];
    }

    protected function rules(): array
    {
        return ['slug' => ['required', 'string', 'max:255'], 'option_id' => ['required', 'integer', 'min:1'], 'expected_stock_on_hand' => ['required', 'integer', 'min:0'], 'quantity_change' => ['required', 'integer', 'min:-1000000', 'max:1000000', 'not_in:0'], 'reason' => ['required', 'string', 'max:255']];
    }
}
