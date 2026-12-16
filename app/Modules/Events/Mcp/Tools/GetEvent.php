<?php

namespace App\Modules\Events\Mcp\Tools;

use App\Modules\Events\Mcp\StaffEventBookingQuery;
use App\Modules\Identity\Mcp\StaffReadTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[IsOpenWorld(false)]
class GetEvent extends StaffReadTool
{
    protected string $name = 'get_event';

    protected string $description = 'Get one Byruha event by slug, including its dates and enrollment state.';

    protected string $permission = 'View:Event';

    public function __construct(private StaffEventBookingQuery $query) {}

    public function schema(JsonSchema $schema): array
    {
        return ['slug' => $schema->string()->max(255)->required()];
    }

    protected function rules(): array
    {
        return ['slug' => ['required', 'string', 'max:255']];
    }

    protected function read(array $arguments): ?array
    {
        $event = $this->query->events()->where('slug', $arguments['slug'])->first();

        return $event === null ? null : $this->query->event($event);
    }
}
