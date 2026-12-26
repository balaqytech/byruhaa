<?php

namespace App\Modules\Events\Mcp\Tools;

use App\Modules\Events\Models\Booking;
use App\Modules\Events\Models\BookingFamilyMember;
use App\Modules\Events\Services\BookingPaymentSummary;
use App\Modules\Identity\Mcp\StaffReadTool;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Collection;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly]
class GetBookingDetails extends StaffReadTool
{
    protected string $name = 'get_booking_details';

    protected string $description = 'Read booking review details, customer name, participant names, contract status and payment totals. No contact details, signatures, or medical notes.';

    protected string $permission = 'View:Booking';

    public function __construct(private BookingPaymentSummary $payments) {}

    public function shouldRegister(): bool
    {
        return (bool) config('staff-mcp.management_enabled');
    }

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
        $booking = Booking::query()->where('reference', $arguments['reference'])
            ->with(['customer:id,name', 'event:id,name,slug', 'familyMembers.familyMember:id,name,grade', 'familyMembers.contract:id,booking_family_member_id,state,signed_at,superseded_at'])->first();
        if ($booking === null) {
            return null;
        }
        $this->payments->load(new Collection([$booking]));

        return [
            'reference' => $booking->reference,
            'state' => $booking->state->getValue(),
            'customer_name' => $booking->customer->name,
            'event_title' => $booking->event->name,
            'event_slug' => $booking->event->slug,
            'participants' => $booking->familyMembers->map(fn (BookingFamilyMember $member): array => [
                'name' => $member->familyMember->name,
                'grade' => $member->familyMember->grade,
                'contract_state' => $member->contract?->state->getValue(),
                'signed_at' => $member->contract?->signed_at?->toIso8601String(),
            ])->all(),
            ...$this->payments->forBooking($booking),
            'refund_review_required' => $booking->refund_review_required,
        ];
    }
}
