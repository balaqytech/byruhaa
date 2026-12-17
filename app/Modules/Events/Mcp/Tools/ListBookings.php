<?php

namespace App\Modules\Events\Mcp\Tools;

use App\Modules\Events\Mcp\StaffEventBookingQuery;
use App\Modules\Events\States\Booking\Approved;
use App\Modules\Events\States\Booking\Cancelled;
use App\Modules\Events\States\Booking\PendingReview;
use App\Modules\Events\States\Booking\Rejected;
use App\Modules\Identity\Mcp\StaffReadTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[IsOpenWorld(false)]
class ListBookings extends StaffReadTool
{
    protected string $name = 'list_bookings';

    protected string $description = 'List booking summaries. Filter by event slug and booking state. Use total for the count of all matching bookings across pages.';

    protected string $permission = 'ViewAny:Booking';

    public function __construct(private StaffEventBookingQuery $query) {}

    public function schema(JsonSchema $schema): array
    {
        return [
            'event_slug' => $schema->string()->max(255),
            'state' => $schema->string()->enum($this->states()),
            'page' => $schema->integer()->min(1)->max(10000),
            'per_page' => $schema->integer()->min(1)->max(50),
        ];
    }

    protected function rules(): array
    {
        return [
            'event_slug' => ['sometimes', 'string', 'max:255'],
            'state' => ['sometimes', 'string', Rule::in($this->states())],
            'page' => ['sometimes', 'integer', 'min:1', 'max:10000'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ];
    }

    protected function read(array $arguments): array
    {
        $page = $this->query->bookings()
            ->when(isset($arguments['event_slug']), fn (Builder $query) => $query
                ->whereHas('event', fn (Builder $event) => $event->where('slug', $arguments['event_slug'])))
            ->when(isset($arguments['state']), fn (Builder $query) => $query->where('state', $arguments['state']))
            ->orderByDesc('id')
            ->paginate((int) ($arguments['per_page'] ?? 20), page: (int) ($arguments['page'] ?? 1));

        return $this->query->page($page, $this->query->booking(...));
    }

    /** @return list<string> */
    private function states(): array
    {
        return [PendingReview::$name, Approved::$name, Rejected::$name, Cancelled::$name];
    }
}
