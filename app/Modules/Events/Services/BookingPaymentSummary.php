<?php

namespace App\Modules\Events\Services;

use App\Enums\PaymentRefundState;
use App\Enums\PaymentState;
use App\Modules\Events\Models\Booking;
use App\Modules\Events\Models\BookingInstallment;
use App\Modules\Finance\Models\Payment;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\Relation;

class BookingPaymentSummary
{
    /** @param Collection<int, Booking> $bookings */
    public function load(Collection $bookings): void
    {
        $bookings->load([
            'installments.payments' => function (Relation $payments): void {
                $payments->getQuery()->select(['id', 'booking_installment_id', 'amount_baisa', 'currency', 'state'])
                    ->whereIn('state', [PaymentState::Paid, PaymentState::PartiallyRefunded, PaymentState::Refunded])
                    ->withSum(['refunds as completed_refund_baisa' => fn ($refunds) => $refunds->where('state', PaymentRefundState::Succeeded)], 'amount_baisa');
            },
        ]);
    }

    /** @return array{amount_baisa: int, paid_baisa: int, currency: string, payment_status: string} */
    public function forBooking(Booking $booking): array
    {
        $payments = $booking->installments
            ->flatMap(fn (BookingInstallment $installment) => $installment->payments)
            ->filter(fn (Payment $payment): bool => $payment->currency === $booking->currency);
        $paidBaisa = $payments->sum(static fn (Payment $payment): int => $payment->state === PaymentState::Refunded
            ? 0
            : max(0, $payment->amount_baisa - (int) $payment->getAttribute('completed_refund_baisa')));

        return [
            'amount_baisa' => $booking->total_baisa,
            'paid_baisa' => $paidBaisa,
            'currency' => $booking->currency,
            'payment_status' => match (true) {
                $booking->total_baisa === 0 => 'not_required',
                $paidBaisa >= $booking->total_baisa => 'paid',
                $paidBaisa > 0 => 'partially_paid',
                $payments->isNotEmpty() => 'refunded',
                default => 'unpaid',
            },
        ];
    }
}
