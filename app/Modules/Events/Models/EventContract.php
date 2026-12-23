<?php

namespace App\Modules\Events\Models;

use App\Modules\Events\States\Booking\Cancelled;
use App\Modules\Events\States\Booking\Rejected;
use App\Modules\Events\States\Contract\AwaitingSignature;
use App\Modules\Events\States\Contract\ContractState;
use App\Modules\Events\States\Contract\Signed;
use App\Services\Webhooks\ByruhaaWebhookSender;
use Database\Factories\EventContractFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Spatie\ModelStates\HasStates;

/**
 * @property int $id
 * @property int $booking_family_member_id
 * @property ContractState $state
 * @property string $contract_html
 * @property array<string, mixed>|null $participant_extra_answers
 * @property Carbon|null $participant_extra_completed_at
 * @property string|null $signature_path
 * @property string|null $signed_name
 * @property string|null $signed_ip
 * @property Carbon|null $signed_at
 * @property Carbon|null $superseded_at
 */
#[Fillable(['booking_family_member_id', 'state', 'contract_html', 'participant_extra_answers', 'participant_extra_completed_at', 'signature_path', 'signed_name', 'signed_ip', 'signed_at', 'superseded_at'])]
class EventContract extends Model
{
    /** @use HasFactory<EventContractFactory> */
    use HasFactory, HasStates;

    protected static function newFactory(): EventContractFactory
    {
        return EventContractFactory::new();
    }

    /**
     * @return BelongsTo<BookingFamilyMember, $this>
     */
    public function bookingFamilyMember(): BelongsTo
    {
        return $this->belongsTo(BookingFamilyMember::class);
    }

    public function sign(string $signatureDataUrl, string $signedName, ?string $ipAddress = null): void
    {
        if (! preg_match('/^data:image\/png;base64,(?<payload>.+)$/', $signatureDataUrl, $matches)) {
            throw ValidationException::withMessages([
                'signature' => __('ui.messages.signature_must_be_png'),
            ]);
        }

        $signature = base64_decode($matches['payload'], true);

        if ($signature === false) {
            throw ValidationException::withMessages([
                'signature' => __('ui.messages.invalid_signature'),
            ]);
        }

        $member = $this->bookingFamilyMember()->with('booking')->firstOrFail();
        DB::transaction(function () use ($member, $signature, $signedName, $ipAddress): void {
            Event::query()->whereKey($member->booking->event_id)->lockForUpdate()->firstOrFail();
            $booking = Booking::query()->whereKey($member->booking_id)->lockForUpdate()->firstOrFail();
            $contract = self::query()->whereKey($this->id)->lockForUpdate()->firstOrFail();
            abort_unless($contract->state instanceof AwaitingSignature
                && $contract->superseded_at === null
                && ! $booking->state instanceof Cancelled
                && ! $booking->state instanceof Rejected, 403, 'This contract can no longer be signed.');

            $path = "contracts/signatures/{$contract->id}.png";
            Storage::disk('local')->put($path, $signature);

            $contract->forceFill([
                'signature_path' => $path,
                'signed_name' => $signedName,
                'signed_ip' => $ipAddress,
                'signed_at' => now(),
            ])->save();
            $contract->state->transitionTo(Signed::class);

            if ($booking->hasSignedContracts()) {
                app(ByruhaaWebhookSender::class)->sendBookingContractsSigned($booking);
            }
        });
        $this->refresh();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'state' => ContractState::class,
            'participant_extra_answers' => 'array',
            'participant_extra_completed_at' => 'datetime',
            'signed_at' => 'datetime',
            'superseded_at' => 'datetime',
        ];
    }
}
