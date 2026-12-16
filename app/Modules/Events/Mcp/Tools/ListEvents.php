<?php

namespace App\Modules\Events\Mcp\Tools;

use App\Modules\Events\Mcp\StaffEventBookingQuery;
use App\Modules\Identity\Mcp\StaffReadTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[IsOpenWorld(false)]
class ListEvents extends StaffReadTool
{
    protected string $name = 'list_events';

    protected string $description = 'List Byruha events with dates and enrollment states. The total counts all visible events.';

    protected string $permission = 'ViewAny:Event';

    public function __construct(private StaffEventBookingQuery $query) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'page' => $schema->integer()->min(1)->max(10000),
            'per_page' => $schema->integer()->min(1)->max(50),
        ];
    }

    protected function rules(): array
    {
        return [
            'page' => ['sometimes', 'integer', 'min:1', 'max:10000'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ];
    }

    protected function read(array $arguments): array
    {
        $page = $this->query->events()
            ->orderByDesc('starts_at')
            ->orderByDesc('id')
            ->paginate((int) ($arguments['per_page'] ?? 20), page: (int) ($arguments['page'] ?? 1));

        return $this->query->page($page, $this->query->event(...));
    }
}
