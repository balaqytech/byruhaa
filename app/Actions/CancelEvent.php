<?php

namespace App\Actions;

use App\Enums\EventCancellationStatus;
use App\Enums\EventEnrollmentStatus;
use App\Enums\EventStatus;
use App\Enums\PaymentState;
use App\Jobs\ProcessEventCancellation;
use App\Models\EventCancellation;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventAddonOrder;
use App\Modules\Finance\Models\Payment;
use App\Notifications\EventCancelledNotification;
use App\Services\Webhooks\ByruhaaWebhookSender;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

class CancelEvent
{
    public function __construct(private ByruhaaWebhookSender $webhookSender) {}

    public function execute(Event $event, string $reason, ?int $cancelledByUserId = null): EventCancellation
    {
        $cancellation = DB::transaction(function () use ($event, $reason, $cancelledByUserId): EventCancellation {
            $event = Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            $existing = EventCancellation::query()->where('event_id', $event->id)->first();

            if ($existing instanceof EventCancellation) {
                return $existing;
            }

            $payments = Payment::query()
                ->where(function ($query) use ($event): void {
                    $query->whereHas('bookingInstallment.paymentSchedule.booking', fn ($bookingQuery) => $bookingQuery->where('event_id', $event->id))
                        ->orWhere(fn ($addonQuery) => $addonQuery->where('subject_type', 'event_addon_order')->whereIn('subject_reference',
                            EventAddonOrder::query()->whereHas('booking', fn ($bookingQuery) => $bookingQuery->where('event_id', $event->id))->select('reference')));
                })
                ->whereIn('state', [PaymentState::Paid->value, PaymentState::PartiallyRefunded->value])
                ->with('refunds')
                ->get();

            $cancellation = EventCancellation::query()->create([
                'event_id' => $event->id,
                'cancelled_by_user_id' => $cancelledByUserId,
                'status' => EventCancellationStatus::Pending,
                'reason' => trim($reason),
                'currency' => $event->currency,
                'bookings_count' => $event->bookings()->count(),
                'payments_count' => $payments->count(),
                'refundable_amount_baisa' => $payments->sum(fn (Payment $payment): int => $payment->refundableAmountBaisa()),
                'requested_at' => now(),
            ]);

            $event->forceFill([
                'status' => EventStatus::Cancelled,
                'enrollment_status' => EventEnrollmentStatus::BookingClosed,
            ])->save();

            $this->webhookSender->sendEventCancelled($cancellation);
            DB::afterCommit(function () use ($cancellation): void {
                ProcessEventCancellation::dispatch($cancellation->id);
                $customers = Event::query()->findOrFail($cancellation->event_id)
                    ->bookings()->with('customer')->get()->pluck('customer')->unique('id');
                Notification::send($customers, new EventCancelledNotification($cancellation->id));
                $cancellation->forceFill(['customers_notified_at' => now()])->save();
            });

            return $cancellation;
        });

        return $cancellation->refresh();
    }
}
