<?php

namespace App\Modules\Events\Services;

use App\Enums\LedgerAccountType;
use App\Enums\PaymentRefundState;
use App\Enums\PaymentState;
use App\Exceptions\IdempotencyConflict;
use App\Jobs\ProcessEventCancellation;
use App\Modules\Events\Models\Booking;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventAddonOrder;
use App\Modules\Events\Models\EventAddonOrderLine;
use App\Modules\Events\Models\EventAddonPolicy;
use App\Modules\Events\Models\EventAddonRefundRequest;
use App\Modules\Events\Models\EventAddonRefundRequestLine;
use App\Modules\Events\Models\EventAddonRule;
use App\Modules\Events\States\Booking\Cancelled;
use App\Modules\Finance\Actions\PostFinancialEvent;
use App\Modules\Finance\Contracts\PaymentService;
use App\Modules\Finance\Models\LedgerAccount;
use App\Modules\Finance\Models\PaymentRefund;
use App\Modules\Identity\Models\User;
use App\Services\Webhooks\UchatWebhookTransport;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

final class EventAddonRefunds
{
    public function __construct(
        private PaymentService $payments,
        private EventAddonPayments $addonPayments,
        private PostFinancialEvent $ledger,
        private UchatWebhookTransport $webhooks,
    ) {}

    private function lockOrder(EventAddonOrder $order): EventAddonOrder
    {
        $booking = Booking::query()->findOrFail($order->booking_id);
        Event::query()->whereKey($booking->event_id)->lockForUpdate()->firstOrFail();
        Booking::query()->whereKey($booking->id)->lockForUpdate()->firstOrFail();

        return EventAddonOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
    }

    /** @param list<int> $lineIds */
    public function request(EventAddonOrder $order, array $lineIds, string $reason, string $key, bool $eventCancellation = false): EventAddonRefundRequest
    {
        return DB::transaction(function () use ($order, $lineIds, $reason, $key, $eventCancellation): EventAddonRefundRequest {
            $order = $this->lockOrder($order);
            $lineIds = array_values(array_unique($lineIds));
            sort($lineIds);
            $hash = hash('sha256', json_encode([$order->id, $lineIds, trim($reason)], JSON_THROW_ON_ERROR));
            $existing = EventAddonRefundRequest::query()->where('event_addon_order_id', $order->id)->where('idempotency_key', $key)->first();
            if ($existing !== null) {
                if (! hash_equals($existing->request_hash, $hash)) {
                    throw new IdempotencyConflict;
                }

                return $existing->load('lines');
            }
            if ($order->paid_at === null || $order->payment_reference === null || $lineIds === [] || blank($reason)) {
                throw ValidationException::withMessages(['refund' => 'addon_refund_unavailable']);
            }
            $policy = EventAddonPolicy::query()->where('event_id', $order->booking?->event_id)->first();
            if (! $eventCancellation && $policy?->refund_close_at?->lt(now())) {
                throw ValidationException::withMessages(['refund' => 'addon_refund_window_closed']);
            }
            $lines = $order->lines()->whereIn('id', $lineIds)->whereIn('status', ['paid', 'cancelled'])->get();
            if ($lines->count() !== count($lineIds)) {
                throw ValidationException::withMessages(['lines' => 'addon_refund_invalid_lines']);
            }
            if (! $eventCancellation) {
                $this->assertNoDependentClaims($lineIds);
            }
            $reserved = EventAddonRefundRequestLine::query()->whereIn('event_addon_order_line_id', $lineIds)
                ->whereHas('refund', fn ($query) => $query->whereNotIn('status', ['rejected']))->exists();
            if ($reserved) {
                throw ValidationException::withMessages(['lines' => 'addon_refund_already_requested']);
            }
            $refund = EventAddonRefundRequest::query()->create([
                'event_addon_order_id' => $order->id, 'idempotency_key' => $key,
                'request_hash' => $hash, 'reason' => trim($reason), 'requested_baisa' => $lines->sum('unit_price_baisa'),
                'currency' => $order->currency, 'payment_reference' => $order->payment_reference,
                'status' => 'pending_review',
            ]);
            foreach ($lines as $line) {
                $refund->lines()->create(['event_addon_order_line_id' => $line->id, 'requested_baisa' => $line->unit_price_baisa]);
            }
            $this->notify($refund, 'event_addon_refund.requested');

            return $refund->load('lines');
        });
    }

    /** @param list<int> $lineIds */
    private function assertNoDependentClaims(array $lineIds): void
    {
        $lines = EventAddonOrderLine::query()->whereIn('id', $lineIds)->where('active_claim', true)->get();
        foreach ($lines as $line) {
            $dependents = EventAddonRule::query()->where('type', 'requires')->where('related_event_addon_id', $line->event_addon_id)->pluck('event_addon_id');
            if ($dependents->isNotEmpty() && EventAddonOrderLine::query()
                ->where('booking_family_member_id', $line->booking_family_member_id)->where('active_claim', true)
                ->whereIn('event_addon_id', $dependents)->whereNotIn('id', $lineIds)->exists()) {
                throw ValidationException::withMessages(['refund' => 'addon_refund_dependent_claim']);
            }
        }
    }

    /** A second verified capture has no additional service lines; Finance refunds that specific payment. */
    public function requestDuplicateCapture(EventAddonOrder $order, string $paymentReference, int $amountBaisa): EventAddonRefundRequest
    {
        return DB::transaction(function () use ($order, $paymentReference, $amountBaisa): EventAddonRefundRequest {
            $order = $this->lockOrder($order);
            $key = 'duplicate-capture:'.$paymentReference;
            $refund = EventAddonRefundRequest::query()->firstOrCreate(
                ['event_addon_order_id' => $order->id, 'idempotency_key' => $key],
                [
                    'request_hash' => hash('sha256', $key), 'reason' => 'Duplicate verified payment capture',
                    'requested_baisa' => $amountBaisa, 'currency' => $order->currency,
                    'payment_reference' => $paymentReference, 'status' => 'pending_review',
                ],
            );
            if ($refund->wasRecentlyCreated) {
                $this->notify($refund, 'event_addon_refund.requested');
            }

            return $refund;
        });
    }

    /** Reconcile an already verified provider refund without issuing another refund request. */
    public function reconcileRefund(EventAddonRefundRequest $refund): EventAddonRefundRequest
    {
        $attempt = PaymentRefund::query()->where('operation_key', $refund->provider_operation_key)->with('payment')->first();
        if ($attempt !== null && $attempt->state === PaymentRefundState::Succeeded
            && $attempt->payment?->reference === $refund->payment_reference
            && $attempt->amount_baisa === $refund->requested_baisa && $attempt->currency === $refund->currency) {
            return $this->complete($refund);
        }

        return $refund;
    }

    public function approve(EventAddonRefundRequest $refund, User $staff): EventAddonRefundRequest
    {
        abort_unless($staff->isPanelAdministrator() || $staff->can('Update:PaymentRefund') || $staff->can('Create:PaymentRefund'), 403);

        return $this->process($refund, $staff->id);
    }

    public function reject(EventAddonRefundRequest $refund, User $staff): EventAddonRefundRequest
    {
        abort_unless($staff->isPanelAdministrator() || $staff->can('Update:PaymentRefund') || $staff->can('Create:PaymentRefund'), 403);

        return DB::transaction(function () use ($refund, $staff): EventAddonRefundRequest {
            $this->lockOrder($refund->order);
            $refund = EventAddonRefundRequest::query()->whereKey($refund->id)->lockForUpdate()->firstOrFail();
            if ($refund->status !== 'pending_review' || ! $refund->lines()->exists() || $refund->order?->status === 'refund_review_required' || $refund->order?->booking?->state instanceof Cancelled) {
                throw ValidationException::withMessages(['refund' => 'addon_refund_not_pending']);
            }
            $refund->update(['status' => 'rejected', 'reviewed_by_user_id' => $staff->id, 'reviewed_at' => now()]);
            $this->notify($refund, 'event_addon_refund.updated');

            return $refund;
        });
    }

    private function process(EventAddonRefundRequest $refund, ?int $staffId): EventAddonRefundRequest
    {
        $refund = DB::transaction(function () use ($refund, $staffId): EventAddonRefundRequest {
            $this->lockOrder($refund->order);
            $refund = EventAddonRefundRequest::query()->whereKey($refund->id)->lockForUpdate()->firstOrFail();
            if ($refund->status !== 'pending_review') {
                return $refund;
            }
            $lineIds = array_values($refund->lines()->pluck('event_addon_order_line_id')->map(fn ($id): int => (int) $id)->all());
            if ($staffId !== null) {
                $this->assertNoDependentClaims($lineIds);
            }
            $refund->update(['status' => 'processing', 'reviewed_by_user_id' => $staffId, 'reviewed_at' => now(), 'provider_operation_key' => 'event-addon-refund:'.$refund->id]);
            // Approval is the authoritative cancellation; retain financial history, release only those services.
            EventAddonOrderLine::query()->whereIn('id', $refund->lines()->pluck('event_addon_order_line_id'))->update(['status' => 'cancelled', 'active_claim' => null, 'released_at' => now()]);

            return $refund;
        });
        if (! $refund->wasChanged('status') || $refund->status !== 'processing') {
            return in_array($refund->status, ['processing', 'manual_required'], true) ? $this->reconcileRefund($refund) : $refund;
        }

        try {
            $result = $this->payments->refundPayment($refund->payment_reference, $refund->requested_baisa, $refund->reason, $refund->provider_operation_key);
            if ($result->status !== 'succeeded' || $result->paymentReference !== $refund->payment_reference || $result->amountBaisa !== $refund->requested_baisa || $result->currency !== $refund->currency) {
                return $this->manual($refund);
            }
        } catch (Throwable $exception) {
            report($exception);

            return $this->manual($refund);
        }

        return $this->complete($refund);
    }

    public function confirmManual(EventAddonRefundRequest $refund, User $staff, string $providerReference, string $evidencePath): EventAddonRefundRequest
    {
        abort_unless($staff->isPanelAdministrator() || $staff->can('Update:PaymentRefund'), 403);
        if (blank($providerReference) || blank($evidencePath)) {
            throw ValidationException::withMessages(['refund' => 'Provider reference and evidence are required.']);
        }
        DB::transaction(function () use ($refund, $staff, $providerReference, $evidencePath): void {
            $this->lockOrder($refund->order);
            $refund = EventAddonRefundRequest::query()->whereKey($refund->id)->lockForUpdate()->firstOrFail();
            if (! in_array($refund->status, ['manual_required', 'processing'], true)) {
                throw ValidationException::withMessages(['refund' => 'addon_refund_not_pending']);
            }
            $attempt = PaymentRefund::query()->where('operation_key', $refund->provider_operation_key)->with('payment')->lockForUpdate()->firstOrFail();
            if ($attempt->payment->reference !== $refund->payment_reference || $attempt->amount_baisa !== $refund->requested_baisa || $attempt->currency !== $refund->currency) {
                throw ValidationException::withMessages(['refund' => 'Refund evidence does not match the original payment.']);
            }
            if ($attempt->state === PaymentRefundState::Succeeded) {
                return;
            }
            if (! in_array($attempt->state, [PaymentRefundState::ManualRequired, PaymentRefundState::Failed, PaymentRefundState::Pending], true)) {
                throw ValidationException::withMessages(['refund' => 'Provider outcome must be reconciled before manual confirmation.']);
            }
            // A recently processing attempt may still be in flight; don't race the provider call.
            if ($attempt->state === PaymentRefundState::Pending && $attempt->created_at?->gt(now()->subMinutes(5))) {
                throw ValidationException::withMessages(['refund' => 'Provider refund is still processing.']);
            }
            $payment = $attempt->payment()->lockForUpdate()->firstOrFail();
            $otherRefunded = (int) $payment->refunds()->whereKeyNot($attempt->id)->where('state', PaymentRefundState::Succeeded->value)->sum('amount_baisa');
            if ($otherRefunded + $attempt->amount_baisa > $payment->amount_baisa) {
                throw ValidationException::withMessages(['refund' => 'Refund exceeds the verified payment.']);
            }
            if (PaymentRefund::query()->where('provider_refund_id', $providerReference)->whereKeyNot($attempt->id)->exists()) {
                throw ValidationException::withMessages(['refund' => 'Provider refund reference already used.']);
            }
            $attempt->forceFill([
                'state' => PaymentRefundState::Succeeded, 'provider_refund_id' => $providerReference,
                'provider_status' => 'manually_confirmed', 'resolution_method' => 'provider_verified',
                'manual_reference' => $providerReference, 'manual_evidence_path' => $evidencePath,
                'manually_completed_at' => now(), 'manually_completed_by_user_id' => $staff->id,
                'processed_at' => now(),
            ])->save();
            $refunded = (int) $payment->refunds()->where('state', PaymentRefundState::Succeeded->value)->sum('amount_baisa');
            $payment->forceFill(['state' => $refunded >= $payment->amount_baisa ? PaymentState::Refunded : PaymentState::PartiallyRefunded])->save();
        });

        $completed = $this->complete($refund);
        $cancellation = $completed->order?->booking?->event?->cancellation;
        if ($cancellation !== null) {
            ProcessEventCancellation::dispatch($cancellation->id)->afterCommit();
        }

        return $completed;
    }

    private function complete(EventAddonRefundRequest $refund): EventAddonRefundRequest
    {
        return DB::transaction(function () use ($refund): EventAddonRefundRequest {
            $order = $this->lockOrder($refund->order);
            $refund = EventAddonRefundRequest::query()->whereKey($refund->id)->lockForUpdate()->firstOrFail();
            if ($refund->status === 'refunded') {
                return $refund;
            }
            $this->ledger->execute(
                'event-addon-refund:'.$refund->id, 'event_addon_refund', 'event_addon_refund', $refund->id,
                'Event add-on refund '.$refund->reference, $refund->currency, now(), [
                    ['code' => LedgerAccount::CUSTOMER_DEPOSITS_CODE, 'name' => 'Customer deposits', 'type' => LedgerAccountType::Liability, 'debit' => $refund->requested_baisa, 'credit' => 0],
                    ['code' => LedgerAccount::THAWANI_CLEARING_CODE, 'name' => 'Thawani clearing', 'type' => LedgerAccountType::Asset, 'debit' => 0, 'credit' => $refund->requested_baisa],
                ],
            );
            foreach ($refund->lines as $line) {
                $line->update(['refunded_baisa' => $line->requested_baisa]);
                $line->orderLine()->update(['status' => 'refunded']);
            }
            $refund->update(['status' => 'refunded']);
            if ($refund->lines()->exists() && ! $order->lines()->where('status', '!=', 'refunded')->exists()) {
                $order->update(['status' => 'refunded', 'cancelled_at' => now()]);
            }
            $this->notify($refund, 'event_addon_refund.updated');
            $this->webhooks->record($refund, [
                'event' => 'payment.refunded', 'domain' => 'events', 'occurred_at' => now()->toJSON(),
                'customer_phone' => $order->booking?->customer?->phone_number,
                'data' => [
                    'refund' => $this->data($refund),
                    'payment' => ['reference' => $refund->payment_reference, 'subject_type' => 'event_addon_order', 'subject_reference' => $order->reference],
                    'booking' => ['reference' => $order->booking?->reference],
                ],
            ], deliveryKey: 'confirmed');

            return $refund->load('lines');
        });
    }

    private function manual(EventAddonRefundRequest $refund): EventAddonRefundRequest
    {
        $refund->update(['status' => 'manual_required']);
        $this->notify($refund, 'event_addon_refund.updated');

        return $refund;
    }

    /** @return array<string, mixed> */
    public function data(EventAddonRefundRequest $refund): array
    {
        $refund->loadMissing(['lines', 'order.booking']);

        return [
            'reference' => $refund->reference, 'order_reference' => $refund->order?->reference,
            'booking_reference' => $refund->order?->booking?->reference, 'status' => $refund->status,
            'requested_baisa' => $refund->requested_baisa, 'refunded_baisa' => $refund->status === 'refunded' ? $refund->requested_baisa : 0,
            'currency' => $refund->currency, 'payment_reference' => $refund->payment_reference,
            'lines' => $refund->lines->map(fn (EventAddonRefundRequestLine $line): array => ['order_line_id' => $line->event_addon_order_line_id, 'requested_baisa' => $line->requested_baisa, 'refunded_baisa' => $line->refunded_baisa])->values()->all(),
        ];
    }

    private function notify(EventAddonRefundRequest $refund, string $event): void
    {
        $this->webhooks->record($refund, [
            'event' => $event, 'domain' => 'events', 'occurred_at' => now()->toJSON(),
            'customer_phone' => $refund->order?->booking?->customer?->phone_number,
            'data' => ['refund' => $this->data($refund)],
        ], deliveryKey: $refund->status);
    }

    /** On booking cancellation, cancel and request line refunds. Only whole-event cancellation authorizes automatic payout. */
    public function cancelBooking(Booking $booking, string $reason, bool $autoRefund = false): void
    {
        $unresolved = false;
        foreach (EventAddonOrder::query()->where('booking_id', $booking->id)->get() as $order) {
            try {
                if ($order->paid_at === null) {
                    $this->addonPayments->expire($order, force: true);
                    $order->refresh();
                }
                if ($order->paid_at === null) {
                    if (! in_array($order->status, ['expired', 'cancelled'], true)) {
                        $unresolved = true;
                    }

                    continue;
                }
                DB::transaction(function () use ($order): void {
                    $this->lockOrder($order)->lines()->where('status', 'paid')->update(['status' => 'cancelled', 'active_claim' => null, 'released_at' => now()]);
                });
                if ($autoRefund) {
                    foreach (EventAddonRefundRequest::query()->where('event_addon_order_id', $order->id)->where('status', 'pending_review')->get() as $refund) {
                        $this->process($refund, null);
                    }
                }
                $reservedIds = EventAddonRefundRequestLine::query()->whereHas('refund', fn ($query) => $query->where('event_addon_order_id', $order->id)->where('status', '!=', 'rejected'))->pluck('event_addon_order_line_id');
                $ids = array_values($order->lines()->whereIn('status', ['paid', 'cancelled'])->whereNotIn('id', $reservedIds)->pluck('id')->map(fn ($id): int => (int) $id)->all());
                if ($ids !== []) {
                    $key = 'booking-cancel:'.$order->id.':'.hash('sha256', implode(',', $ids));
                    $refund = $this->request($order, $ids, $reason, $key, eventCancellation: true);
                    if ($autoRefund) {
                        $this->process($refund, null);
                    }
                }
                if ($autoRefund) {
                    foreach (EventAddonRefundRequest::query()->where('event_addon_order_id', $order->id)->whereIn('status', ['processing', 'manual_required'])->get() as $refund) {
                        $this->reconcileRefund($refund);
                    }
                }
                if ($autoRefund && EventAddonRefundRequest::query()->where('event_addon_order_id', $order->id)->whereIn('status', ['pending_review', 'processing', 'manual_required'])->exists()) {
                    $unresolved = true;
                }
            } catch (Throwable $exception) {
                report($exception);
                $unresolved = true;
            }
        }
        if ($unresolved) {
            throw ValidationException::withMessages(['addons' => 'addon_refund_needs_attention']);
        }
    }
}
