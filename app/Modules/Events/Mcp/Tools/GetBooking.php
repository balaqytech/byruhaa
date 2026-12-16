<?php

namespace App\Modules\Events\Mcp\Tools;

use App\Modules\Events\Mcp\StaffEventBookingQuery;
use App\Modules\Identity\Mcp\StaffReadTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
#[IsOpenWorld(false)]
class GetBooking extends StaffReadTool
{
    protected string $name = 'get_booking';

    protected string $description = 'Get a booking summary by its Byruha booking reference.';

    protected string $permission = 'View:Booking';

    public function __construct(private StaffEventBookingQuery $query) {}

    public function schema(JsonSchema $schema): array
    {
        return ['reference' => $schema->string()->max(100)->required()];
    }

    protected function rules(): array
    {
        return ['reference' => ['required', 'string', 'max:100']];
    }

    protected function read(array $arguments): ?array
    {
        $booking = $this->query->bookings()->where('reference', $arguments['reference'])->first();

        return $booking === null ? null : $this->query->booking($booking);
    }
}
