<?php

namespace App\Modules\Events\Mcp\Tools;

use App\Modules\Events\Models\Event;
use App\Modules\Identity\Mcp\StaffReadTool;
use App\Support\Mcp\StaffMcpRevision;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class ListEventPaymentPlans extends StaffReadTool
{
    protected string $name = 'list_event_payment_plans';

    protected string $description = 'List event payment plan templates, not individual customer payment schedules.';

    protected string $permission = 'ViewAny:EventPaymentPlan';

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

        return $event?->paymentPlans()->with('installments')->orderBy('id')->paginate((int) ($arguments['per_page'] ?? 20), ['*'], page: (int) ($arguments['page'] ?? 1))->through(fn ($plan): array => [...$plan->only(['id', 'name', 'is_active']), 'installments' => $plan->installments->map(fn ($row): array => $row->only(['id', 'event_payment_plan_id', 'name', 'sequence', 'percentage', 'due_date']))->all(), 'revision' => StaffMcpRevision::of([...$plan->getRawOriginal(), 'installments' => $plan->installments->map(fn ($row): array => $row->getRawOriginal())->all()])])->toArray();
    }
}
