<?php

namespace App\Modules\Store\Mcp\Tools;

use App\Modules\Store\Mcp\StoreReadTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ListStoreOrders extends StoreReadTool
{
    protected string $name = 'list_store_orders';

    protected string $description = 'List store orders by status, payment method and optional paired Muscat dates. No customer contacts or tokens.';

    protected string $permission = 'ViewAny:Order';

    public function schema(JsonSchema $schema): array
    {
        return ['status' => $schema->string()->enum(['pending_payment', 'confirmed', 'accepted', 'preparing', 'ready_for_pickup', 'completed', 'rejected', 'cancelled', 'expired', 'refund_pending', 'refunded']), 'payment_method' => $schema->string()->enum(['thawani', 'wallet', 'cash']), 'from' => $schema->string(), 'to' => $schema->string(), 'page' => $schema->integer()->min(1)->max(10000), 'per_page' => $schema->integer()->min(1)->max(50)];
    }

    protected function rules(): array
    {
        return ['status' => ['string', 'in:pending_payment,confirmed,accepted,preparing,ready_for_pickup,completed,rejected,cancelled,expired,refund_pending,refunded'], 'payment_method' => ['string', 'in:thawani,wallet,cash'], 'from' => ['required_with:to', 'date_format:Y-m-d'], 'to' => ['required_with:from', 'date_format:Y-m-d', 'after_or_equal:from'], 'page' => ['integer', 'min:1', 'max:10000'], 'per_page' => ['integer', 'min:1', 'max:50']];
    }

    protected function read(array $arguments): ?array
    {
        return $this->queries->orders($arguments);
    }
}
