<?php

namespace App\Modules\Store\Mcp\Tools;

use App\Modules\Store\Mcp\StoreReadTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class GetStoreSalesSummary extends StoreReadTool
{
    protected string $name = 'get_store_sales_summary';

    protected string $description = 'Gross paid store order totals by currency for inclusive Muscat dates up to 93 days; not net revenue, refunds not deducted.';

    protected string $permission = 'ViewAny:Order';

    public function schema(JsonSchema $schema): array
    {
        return ['from' => $schema->string()->required(), 'to' => $schema->string()->required()];
    }

    protected function rules(): array
    {
        return ['from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from']];
    }

    protected function read(array $arguments): ?array
    {
        return $this->queries->sales($arguments);
    }
}
