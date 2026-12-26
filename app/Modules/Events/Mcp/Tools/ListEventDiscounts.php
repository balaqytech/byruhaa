<?php

namespace App\Modules\Events\Mcp\Tools;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Mcp\StaffReadTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ListEventDiscounts extends StaffReadTool
{
    protected string $name = 'list_event_discounts';

    protected string $description = 'List event-specific discounts and their amount in baisa per participant.';

    protected string $permission = 'ViewAny:Discount';

    public function shouldRegister(): bool
    {
        return (bool) config('staff-mcp.management_enabled');
    }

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

        return $event?->discounts()->orderBy('id')->paginate((int) ($arguments['per_page'] ?? 20), ['id', 'name', 'amount_baisa', 'currency', 'starts_at', 'ends_at', 'minimum_family_members', 'maximum_family_members', 'is_active'], page: (int) ($arguments['page'] ?? 1))->toArray();
    }
}
