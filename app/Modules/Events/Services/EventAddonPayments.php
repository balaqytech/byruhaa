<?php

namespace App\Modules\Events\Services;

use App\Enums\EventCancellationStatus;
use App\Enums\LedgerAccountType;
use App\Enums\PaymentState;
use App\Jobs\ProcessEventCancellation;
use App\Modules\Events\Models\Booking;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventAddonOrder;
use App\Modules\Events\States\Booking\Approved;
use App\Modules\Finance\Actions\PostFinancialEvent;
use App\Modules\Finance\Contracts\PaymentService;
use App\Modules\Finance\Data\Payments\PaymentCheckoutData;
use App\Modules\Finance\Data\Payments\PaymentCheckoutRequest;
use App\Modules\Finance\Data\Payments\PaymentVerificationData;
use App\Modules\Finance\Models\FinancialEvent;
use App\Modules\Finance\Models\LedgerAccount;
use App\Modules\Finance\Models\Payment;
use App\Services\Webhooks\UchatWebhookTransport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

final class EventAddonPayments
{
    public const SUBJECT = 'event_addon_order';

    public function __construct(
        private PaymentService $payments,
        private PostFinancialEvent $ledger,
        private UchatWebhookTransport $webhooks,
        private EventAddonCheckout $checkout,
    ) {}

    private function lockOrder(EventAddonOrder $order): EventAddonOrder
    {
        $booking = Booking::query()->findOrFail($order->booking_id);
        Event::query()->whereKey($booking->event_id)->lockForUpdate()->firstOrFail();
        Booking::query()->whereKey($booking->id)->lockForUpdate()->firstOrFail();

        return EventAddonOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();
    }

    public function initiate(EventAddonOrder $order): PaymentCheckoutData
    {
        $order = DB::transaction(function () use ($order): EventAddonOrder {
            $order = $this->lockOrder($order);
            $booking = $order->booking;
            if ($order->status !== 'pending_payment' || $order->expires_at->lte(now()) || ! $booking?->state instanceof Approved || ! $booking->event?->isPublished()) {
                throw ValidationException::withMessages(['payment' => 'addon_checkout_unavailable']);
            }

            if ($order->payment_reference !== null && filled($order->checkout_url)) {
                return $order;
            }
            if ($order->payment_reference !== null) {
                throw ValidationException::withMessages(['payment' => 'addon_payment_review_required']);
            }
            // Persist before the provider call. A timeout or crash must never permit a second checkout session.
            $order->update(['status' => 'payment_initiating']);

            return $order->load('lines');
        });

        if ($order->payment_reference !== null && filled($order->checkout_url)) {
            return new PaymentCheckoutData($order->payment_reference, 'pending', $order->checkout_url, $order->total_baisa, $order->currency, null, $order->expires_at);
        }
        try {
            $products = $order->lines->map(fn ($line): array => [
                'name' => Str::limit($line->addon_name_snapshot, 40, ''),
                'quantity' => 1,
                'unit_amount' => $line->unit_price_baisa,
            ])->values()->all();
            $returnUrl = URL::temporarySignedRoute('event-addon-orders.payment-result', now()->addHours(12), ['reference' => $order->reference]);
            $result = $this->payments->initiate(new PaymentCheckoutRequest(
                self::SUBJECT, $order->reference, $order->total_baisa, $order->currency,
                $products, $returnUrl, $returnUrl, ['order_reference' => $order->reference], $order->expires_at,
            ));
            if ($result->status !== 'pending' || $result->amountBaisa !== $order->total_baisa || $result->currency !== $order->currency || blank($result->checkoutUrl)) {
                throw ValidationException::withMessages(['payment' => 'addon_payment_review_required']);
            }
        } catch (Throwable $exception) {
            DB::transaction(function () use ($order): void {
                $current = $this->lockOrder($order);
                if ($current->status === 'payment_initiating') {
                    $current->update(['status' => 'payment_review_required']);
                }
            });
            report($exception);
            throw ValidationException::withMessages(['payment' => 'addon_payment_review_required']);
        }

        return DB::transaction(function () use ($order, $result): PaymentCheckoutData {
            $current = $this->lockOrder($order);
            if ($current->status !== 'payment_initiating') {
                // The signed callback may already have arrived.
                return new PaymentCheckoutData($current->payment_reference ?? $result->paymentReference, $current->status, '', $current->total_baisa, $current->currency, null, $current->expires_at);
            }
            $current->update(['status' => 'pending_payment', 'payment_reference' => $result->paymentReference, 'checkout_url' => $result->checkoutUrl]);

            return $result;
        });
    }

    public function confirm(PaymentVerificationData $payment): void
    {
        if ($payment->subjectType !== self::SUBJECT || $payment->status !== 'paid') {
            return;
        }
        DB::transaction(function () use ($payment): void {
            $order = EventAddonOrder::query()->where('reference', $payment->subjectReference)->firstOrFail();
            $order = $this->lockOrder($order);
            if ($order->total_baisa !== $payment->amountBaisa || $order->currency !== $payment->currency) {
                throw ValidationException::withMessages(['payment' => 'addon_payment_mismatch']);
            }
            // Use existing customer deposit liability until Finance recognizes delivery; never coffee revenue.
            $this->ledger->execute(
                'event-addon-payment:'.$payment->paymentReference, 'event_addon_payment', self::SUBJECT, $order->id,
                'Event add-on payment '.$order->reference, $order->currency, $order->paid_at ?? now(), [
                    ['code' => LedgerAccount::THAWANI_CLEARING_CODE, 'name' => 'Thawani clearing', 'type' => LedgerAccountType::Asset, 'debit' => $payment->amountBaisa, 'credit' => 0],
                    ['code' => LedgerAccount::CUSTOMER_DEPOSITS_CODE, 'name' => 'Customer deposits', 'type' => LedgerAccountType::Liability, 'debit' => 0, 'credit' => $payment->amountBaisa],
                ],
            );
            if ($order->paid_at !== null) {
                if ($order->payment_reference !== $payment->paymentReference) {
                    $refund = app(EventAddonRefunds::class)->requestDuplicateCapture($order, $payment->paymentReference, $payment->amountBaisa);
                    if ($refund->wasRecentlyCreated) {
                        $this->reopenCancellation($order);
                    }
                    $this->webhooks->record($order, [
                        'event' => 'event_addon_order.payment_review_required', 'domain' => 'events',
                        'occurred_at' => now()->toJSON(), 'customer_phone' => $order->booking?->customer?->phone_number,
                        'data' => ['order_reference' => $order->reference, 'booking_reference' => $order->booking?->reference, 'payment_reference' => $payment->paymentReference, 'reason' => 'duplicate_capture'],
                    ], deliveryKey: 'duplicate:'.$payment->paymentReference);
                }

                return;
            }
            $booking = $order->booking;
            $canFulfill = in_array($order->status, ['pending_payment', 'payment_initiating', 'payment_review_required'], true)
                && $order->expires_at->gte(now())
                && $booking?->state instanceof Approved
                && $booking->event?->isPublished()
                && ! $order->lines()->whereNull('active_claim')->exists();
            $order->update([
                'paid_at' => now(), 'payment_reference' => $payment->paymentReference, 'checkout_url' => null,
                'status' => $canFulfill ? 'paid' : 'refund_review_required',
            ]);
            if ($canFulfill) {
                $order->lines()->update(['status' => 'paid']);
            } else {
                $order->lines()->update(['status' => 'cancelled', 'active_claim' => null, 'released_at' => now()]);
                app(EventAddonRefunds::class)->request(
                    $order, array_values($order->lines()->pluck('id')->map(fn ($id): int => (int) $id)->all()), 'Payment confirmed after reservation expired or booking cancelled',
                    'late-capture:'.$payment->paymentReference, eventCancellation: true,
                );
                $this->reopenCancellation($order);
            }
            $event = $canFulfill ? 'event_addon_order.paid' : 'event_addon_order.payment_review_required';
            $payload = $this->checkout->orderData($order->fresh());
            $this->webhooks->record($order, [
                'event' => $event, 'domain' => 'events', 'occurred_at' => now()->toJSON(),
                'customer_phone' => $booking?->customer?->phone_number,
                'data' => ['order' => $payload, 'booking' => ['reference' => $booking?->reference]],
            ], deliveryKey: 'capture:'.$payment->paymentReference);
            // Maintain existing generic payment contract while making the subject explicit.
            $this->webhooks->record($order, [
                'event' => 'payment.paid', 'domain' => 'events', 'occurred_at' => now()->toJSON(),
                'customer_phone' => $booking?->customer?->phone_number,
                'data' => ['payment' => ['reference' => $payment->paymentReference, 'subject_type' => self::SUBJECT, 'subject_reference' => $order->reference, 'status' => 'paid', 'amount_baisa' => $payment->amountBaisa, 'currency' => $payment->currency], 'booking' => ['reference' => $booking?->reference], 'addon_order' => $payload],
            ], deliveryKey: 'payment:'.$payment->paymentReference);
        });
    }

    private function reopenCancellation(EventAddonOrder $order): void
    {
        $cancellation = $order->booking?->event?->cancellation;
        if ($cancellation !== null && in_array($cancellation->status, [EventCancellationStatus::Completed, EventCancellationStatus::NeedsAttention], true)) {
            $cancellation->update(['status' => EventCancellationStatus::NeedsAttention, 'completed_at' => null]);
            ProcessEventCancellation::dispatch($cancellation->id)->afterCommit();
        }
    }

    public function reconcileCapturedPayments(): void
    {
        Payment::query()->where('subject_type', self::SUBJECT)
            ->where('state', PaymentState::Paid->value)->whereNotNull('paid_at')
            ->chunkById(100, function ($payments): void {
                $keys = $payments->map(fn (Payment $payment): string => 'event-addon-payment:'.$payment->reference)->all();
                $posted = FinancialEvent::query()->whereIn('event_key', $keys)->pluck('event_key')->all();
                foreach ($payments as $payment) {
                    if (in_array('event-addon-payment:'.$payment->reference, $posted, true)) {
                        continue;
                    }
                    try {
                        $this->confirm(new PaymentVerificationData(self::SUBJECT, (string) $payment->subject_reference,
                            $payment->reference, $payment->amount_baisa, $payment->currency, 'paid',
                            $payment->provider_session_id, $payment->provider_payment_id, $payment->provider_invoice));
                    } catch (Throwable $exception) {
                        report($exception);
                    }
                }
            });
    }

    /** Only release a payment-backed claim after a gateway-verified terminal cancellation, or a checkout never initiated. */
    public function expire(EventAddonOrder $order, bool $force = false): void
    {
        $order = DB::transaction(function () use ($order, $force): EventAddonOrder {
            $order = $this->lockOrder($order);
            if ((! $force && $order->expires_at->gt(now())) || ! in_array($order->status, ['pending_payment', 'payment_initiating', 'payment_review_required'], true)) {
                return $order;
            }
            if ($order->status === 'pending_payment' && $order->payment_reference === null) {
                $this->release($order);
            }

            return $order;
        });
        if ($order->paid_at !== null || ! in_array($order->status, ['pending_payment', 'payment_initiating', 'payment_review_required'], true) || (! $force && $order->expires_at->gt(now()))) {
            return;
        }

        try {
            $verification = $this->payments->verifySubject(self::SUBJECT, $order->reference);
            if ($verification?->status === 'pending') {
                $verification = $this->payments->cancelPayment($verification->paymentReference);
            }
            if ($verification?->status === 'paid') {
                $this->confirm($verification);

                return;
            }
            // Failed/unknown can include provider mismatch, timeouts and ambiguous creates. Retain claim for Finance.
            $definitivelyExpired = $verification?->status === 'failed'
                && Payment::query()->where('reference', $verification->paymentReference)
                    ->where('provider_payment_status', 'expired')->whereNotNull('provider_session_id')->whereNull('paid_at')->exists();
            if ($verification?->status !== 'cancelled' && ! $definitivelyExpired) {
                return;
            }
            DB::transaction(function () use ($order): void {
                $current = $this->lockOrder($order);
                if ($current->paid_at === null && in_array($current->status, ['pending_payment', 'payment_initiating', 'payment_review_required'], true)) {
                    $this->release($current);
                }
            });
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    private function release(EventAddonOrder $order): void
    {
        $order->update(['status' => 'expired', 'cancelled_at' => now(), 'checkout_url' => null]);
        $order->lines()->update(['status' => 'cancelled', 'active_claim' => null, 'released_at' => now()]);
        $this->webhooks->record($order, [
            'event' => 'event_addon_order.cancelled', 'domain' => 'events', 'occurred_at' => now()->toJSON(),
            'customer_phone' => $order->booking?->customer?->phone_number,
            'data' => ['order' => $this->checkout->orderData($order->fresh())],
        ], deliveryKey: 'expired');
    }
}
