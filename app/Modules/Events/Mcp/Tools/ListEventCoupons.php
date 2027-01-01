<?php

namespace App\Modules\Events\Mcp\Tools;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Mcp\StaffReadTool;
use App\Support\Mcp\StaffMcpRevision;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ListEventCoupons extends StaffReadTool
{
    protected string $name = 'list_event_coupons';

    protected string $description = 'List event coupons, validity and current limits.';

    protected string $permission = 'ViewAny:Coupon';

    public function schema(JsonSchema $schema): array
    {
        return ['slug' => $schema->string()->required(), 'page' => $schema->integer()->min(1)->max(10000), 'per_page' => $schema->integer()->min(1)->max(50)];
    }

    protected function rules(): array
    {
        return ['slug' => ['required', 'string', 'max:255'], 'page' => ['sometimes', 'integer', 'min:1', 'max:10000'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:50']];
    }

    protected function read(array $arguments): ?array
    {
        $event = Event::query()->where('slug', $arguments['slug'])->first();

        return $event?->coupons()->orderBy('id')->paginate((int) ($arguments['per_page'] ?? 20), ['*'], page: (int) ($arguments['page'] ?? 1))->through(fn ($coupon): array => [...$coupon->only(['id', 'code', 'name', 'type', 'amount_baisa', 'percentage_basis_points', 'currency', 'expires_at', 'minimum_family_members', 'maximum_family_members', 'maximum_uses', 'maximum_uses_per_customer', 'is_active']), 'revision' => StaffMcpRevision::of($coupon->getRawOriginal())])->toArray();
    }
}
