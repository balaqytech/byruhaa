<?php

use App\Actions\ConfirmManualPaymentRefund;
use App\Enums\BookingInstallmentState;
use App\Enums\PaymentRefundState;
use App\Enums\PaymentState;
use App\Jobs\UchatWebhookJob as CallWebhookJob;
use App\Modules\Events\Models\Booking;
use App\Modules\Events\Models\BookingInstallment;
use App\Modules\Events\Models\BookingPaymentSchedule;
use App\Modules\Events\Models\Event;
use App\Modules\Finance\Actions\RefundPayment;
use App\Modules\Finance\Models\LedgerAccount;
use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Models\PaymentRefund;
use App\Modules\Identity\Models\Customer;
use App\Modules\Identity\Models\User;
use App\Notifications\PaymentRefundedNotification;
use App\Support\Money\MoneyFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    config(['byruhaa.uchat.webhook_bearer_token' => 'outbound-test', 'byruhaa.uchat.webhook_signing_secret' => 'signing-test']);
    config([
        'payments.default' => 'thawani',
        'thawani.mode' => 'test',
        'thawani.test.secret_key' => 'test_secret_key',
        'thawani.test.publishable_key' => 'test_publishable_key',
        'thawani.test.base_url' => 'https://uatcheckout.thawani.om/api/v1',
        'thawani.test.checkout_base_url' => 'https://uatcheckout.thawani.om/pay',
    ]);
});

test('paid payment can be fully refunded through thawani and posts reversal ledger entries', function () {
    Http::preventStrayRequests();
    Http::fake([
        'https://uatcheckout.thawani.om/api/v1/refunds' => Http::response([
            'success' => true,
            'data' => [
                'refund_id' => 'refund_123',
                'status' => 'succeeded',
            ],
        ]),
    ]);

    $payment = refundablePaymentFixture(amountBaisa: 9001);

    $paymentRefund = app(RefundPayment::class)->execute($payment, reason: 'Family cancelled');
    $entries = $paymentRefund->ledgerTransaction()->firstOrFail()->entries()->with('ledgerAccount')->get();

    expect($paymentRefund->state)->toBe(PaymentRefundState::Succeeded)
        ->and($paymentRefund->amount_baisa)->toBe(9001)
        ->and($paymentRefund->provider_refund_id)->toBe('refund_123')
        ->and($payment->refresh()->state)->toBe(PaymentState::Refunded)
        ->and($payment->bookingInstallment->refresh()->state)->toBe(BookingInstallmentState::Pending)
        ->and($entries->sum('debit_baisa'))->toBe(9001)
        ->and($entries->sum('credit_baisa'))->toBe(9001)
        ->and($entries->firstWhere('debit_baisa', 9001)?->ledgerAccount->code)->toBe(LedgerAccount::CUSTOMER_DEPOSITS_CODE)
        ->and($entries->firstWhere('credit_baisa', 9001)?->ledgerAccount->code)->toBe(LedgerAccount::THAWANI_CLEARING_CODE);

    Http::assertSent(function (Request $request): bool {
        return $request->url() === 'https://uatcheckout.thawani.om/api/v1/refunds'
            && $request->hasHeader('thawani-api-key', 'test_secret_key')
            && $request['payment_id'] === 'payment_123'
            && $request['amount'] === 9001
            && $request['reason'] === 'Family cancelled';
    });
});

test('successful refund notifies the customer and queues a refund webhook once', function () {
    config(['byruhaa.uchat.webhook_url' => 'https://partner.test/payment-refunded']);
    Http::preventStrayRequests();
    Http::fake([
        'https://uatcheckout.thawani.om/api/v1/refunds' => Http::response([
            'success' => true,
            'data' => ['refund_id' => 'refund_notified', 'status' => 'succeeded'],
        ]),
    ]);
    Notification::fake();
    Queue::fake();
    $payment = refundablePaymentFixture(amountBaisa: 7000);
    $customer = $payment->bookingInstallment->paymentSchedule->booking->customer;

    $refund = app(RefundPayment::class)->execute($payment);

    Notification::assertSentToTimes($customer, PaymentRefundedNotification::class, 1);
    Queue::assertPushed(CallWebhookJob::class, fn (CallWebhookJob $job): bool => $job->webhookUrl === 'https://partner.test/payment-refunded'
        && $job->payload['event'] === 'payment.refunded'
        && $job->payload['data']['refund']['id'] === $refund->id);
});

test('paid payment can be partially refunded and remains partially refunded', function () {
    Http::preventStrayRequests();
    Http::fake([
        'https://uatcheckout.thawani.om/api/v1/refunds' => Http::response([
            'success' => true,
            'data' => [
                'refund_id' => 'refund_partial',
                'status' => 'succeeded',
            ],
        ]),
    ]);

    $payment = refundablePaymentFixture(amountBaisa: 9001);

    $paymentRefund = app(RefundPayment::class)->execute($payment, 4000, 'Partial refund');

    expect($paymentRefund->state)->toBe(PaymentRefundState::Succeeded)
        ->and($paymentRefund->amount_baisa)->toBe(4000)
        ->and($payment->refresh()->state)->toBe(PaymentState::PartiallyRefunded)
        ->and($payment->refundableAmountBaisa())->toBe(5001)
        ->and(MoneyFactory::formatMinorUnits($payment->refundableAmountBaisa(), $payment->currency))->toBe('5.001')
        ->and($payment->bookingInstallment->refresh()->state)->toBe(BookingInstallmentState::Paid)
        ->and($paymentRefund->ledgerTransaction()->firstOrFail()->entries()->sum('debit_baisa'))->toBe(4000);
});

test('refund action resolves thawani payment id from invoice when missing', function () {
    Http::preventStrayRequests();
    Http::fake([
        'https://uatcheckout.thawani.om/api/v1/payments?checkout_invoice=invoice_123' => Http::response([
            'success' => true,
            'data' => [
                [
                    'payment_id' => 'payment_from_invoice',
                ],
            ],
        ]),
        'https://uatcheckout.thawani.om/api/v1/refunds' => Http::response([
            'success' => true,
            'data' => [
                'refund_id' => 'refund_invoice',
                'status' => 'succeeded',
            ],
        ]),
    ]);

    $payment = refundablePaymentFixture(amountBaisa: 5000);
    $payment->forceFill(['provider_payment_id' => null])->save();

    $paymentRefund = app(RefundPayment::class)->execute($payment);

    expect($paymentRefund->provider_payment_id)->toBe('payment_from_invoice')
        ->and($payment->refresh()->provider_payment_id)->toBe('payment_from_invoice');
});

test('refund action rejects amounts above remaining refundable amount', function () {
    $payment = refundablePaymentFixture(amountBaisa: 5000);

    PaymentRefund::factory()->for($payment)->create([
        'amount_baisa' => 3000,
        'state' => PaymentRefundState::Succeeded,
    ]);

    expect(fn () => app(RefundPayment::class)->execute($payment, 3000))
        ->toThrow(ValidationException::class);
});

test('refund action records failed refund attempts when thawani rejects the request', function () {
    Http::preventStrayRequests();
    Http::fake([
        'https://uatcheckout.thawani.om/api/v1/refunds' => Http::response([
            'success' => false,
            'description' => 'Refund rejected',
            'code' => 4220,
        ], 422),
    ]);

    $payment = refundablePaymentFixture(amountBaisa: 5000);

    expect(fn () => app(RefundPayment::class)->execute($payment))
        ->toThrow(ValidationException::class);

    $paymentRefund = $payment->refunds()->firstOrFail();

    expect($paymentRefund->state)->toBe(PaymentRefundState::Failed)
        ->and($payment->refresh()->state)->toBe(PaymentState::Paid)
        ->and($paymentRefund->response_payload['error'])->toBe('Refund rejected')
        ->and($paymentRefund->response_payload['status'])->toBe(422)
        ->and(data_get($paymentRefund->response_payload, 'response.description'))->toBe('Refund rejected')
        ->and($paymentRefund->ledgerTransaction()->exists())->toBeFalse();
});

test('only an explicitly initiated staff refund emits pending and manual-required notification snapshots', function () {
    config([
        'byruhaa.admin_integration.outbound_events_enabled' => true,
        'byruhaa.uchat.webhook_url' => 'https://n8n.example.test/receive',
    ]);
    Http::preventStrayRequests();
    Http::fake([
        'https://uatcheckout.thawani.om/api/v1/refunds' => Http::response([
            'success' => false,
            'description' => 'Manual refund required',
            'code' => 4300,
        ], 400),
    ]);
    $staff = User::factory()->create();
    $payment = refundablePaymentFixture(amountBaisa: 12000);

    expect(fn () => app(RefundPayment::class)->execute($payment, staff: $staff))
        ->toThrow(ValidationException::class);
    expect(fn () => app(RefundPayment::class)->execute($payment->refresh(), staff: $staff))
        ->toThrow(ValidationException::class);

    $systemPayment = refundablePaymentFixture(amountBaisa: 12001);
    // An authenticated request alone does not make an automatic finance action administrative.
    $this->actingAs($staff, 'web');
    expect(fn () => app(RefundPayment::class)->execute($systemPayment))
        ->toThrow(ValidationException::class);

    $staffRefund = $payment->refunds()->sole();
    $systemRefund = $systemPayment->refunds()->sole();
    expect($staffRefund->state)->toBe(PaymentRefundState::ManualRequired)
        ->and($systemRefund->state)->toBe(PaymentRefundState::ManualRequired)
        ->and($systemRefund->webhookDeliveries()->where('event', 'refund.created')->exists())->toBeFalse();

    $deliveries = $staffRefund->webhookDeliveries()->where('event', 'refund.created')->orderBy('id')->get();
    expect($deliveries)->toHaveCount(2)
        ->and($deliveries->map(fn ($delivery): mixed => data_get($delivery->dispatch_payload, 'data.refund.status'))->all())
        ->toBe(['pending', 'manual_required'])
        ->and($deliveries->map(fn ($delivery): mixed => data_get($delivery->dispatch_payload, 'data.refund.reference'))->unique()->values()->all())
        ->toBe([$staffRefund->reference]);
    foreach ($deliveries as $delivery) {
        expect(data_get($delivery->dispatch_payload, 'actor'))->toBe(['type' => 'admin', 'name' => $staff->name])
            ->and(data_get($delivery->dispatch_payload, 'domain'))->toBe('events');
    }
});

test('thawani code 4300 reserves the amount for manual refund without financial side effects', function () {
    Http::preventStrayRequests();
    Http::fake([
        'https://uatcheckout.thawani.om/api/v1/refunds' => Http::response([
            'success' => false,
            'description' => 'Refund is not allowed, please contact thawani support',
            'code' => 4300,
        ], 400),
    ]);
    $payment = refundablePaymentFixture(amountBaisa: 12000);

    expect(fn () => app(RefundPayment::class)->execute($payment, reason: 'Event cancelled'))
        ->toThrow(ValidationException::class);

    $refund = $payment->refunds()->firstOrFail();
    expect($refund->state)->toBe(PaymentRefundState::ManualRequired)
        ->and($refund->provider_status)->toBe('manual_required')
        ->and($refund->manual_required_at)->not->toBeNull()
        ->and($payment->refresh()->state)->toBe(PaymentState::Paid)
        ->and($payment->refundableAmountBaisa())->toBe(0)
        ->and($refund->ledgerTransaction()->exists())->toBeFalse();

    expect(fn () => app(RefundPayment::class)->execute($payment->refresh(), reason: 'Retry'))
        ->toThrow(ValidationException::class)
        ->and($payment->refunds()->count())->toBe(1);
});

test('admin confirmation completes a manual refund and runs normal accounting and notifications', function () {
    Notification::fake();
    Queue::fake();
    config(['byruhaa.uchat.webhook_url' => 'https://partner.test/webhooks/payment-refunded']);
    $payment = refundablePaymentFixture(amountBaisa: 12000);
    $refund = PaymentRefund::factory()->for($payment)->create([
        'amount_baisa' => 12000,
        'state' => PaymentRefundState::ManualRequired,
        'provider_payment_id' => $payment->provider_payment_id,
        'provider_status' => 'manual_required',
        'manual_required_at' => now()->subDay(),
    ]);
    $user = User::factory()->create();

    $completed = app(ConfirmManualPaymentRefund::class)->execute(
        $refund,
        'THW-MANUAL-987',
        now(),
        $user->id,
        'Confirmed by Thawani support.',
        'refund-evidence/proof.pdf',
    );

    expect($completed->state)->toBe(PaymentRefundState::Succeeded)
        ->and($completed->resolution_method)->toBe('manual')
        ->and($completed->manual_reference)->toBe('THW-MANUAL-987')
        ->and($completed->provider_status)->toBe('manual_completed')
        ->and($completed->ledgerTransaction()->exists())->toBeTrue()
        ->and($payment->refresh()->state)->toBe(PaymentState::Refunded)
        ->and($payment->bookingInstallment->refresh()->state)->toBe(BookingInstallmentState::Pending);

    Notification::assertSentToTimes(
        $payment->bookingInstallment->paymentSchedule->booking->customer,
        PaymentRefundedNotification::class,
        1,
    );
    Queue::assertPushed(CallWebhookJob::class, function (CallWebhookJob $job): bool {
        return $job->webhookUrl === 'https://partner.test/webhooks/payment-refunded'
            && $job->payload['event'] === 'payment.refunded'
            && $job->payload['data']['refund']['method'] === 'manual'
            && $job->payload['data']['refund']['manual_reference'] === 'THW-MANUAL-987'
            && $job->payload['data']['refund']['completed_at'] !== null;
    });
});

function refundablePaymentFixture(int $amountBaisa): Payment
{
    $customer = Customer::factory()->create();
    $event = Event::factory()->create();
    $booking = Booking::factory()->for($customer)->for($event)->create([
        'currency' => 'OMR',
        'subtotal_baisa' => $amountBaisa,
        'total_baisa' => $amountBaisa,
    ]);
    $schedule = BookingPaymentSchedule::factory()->for($booking)->create([
        'currency' => 'OMR',
        'subtotal_baisa' => $amountBaisa,
        'total_baisa' => $amountBaisa,
    ]);
    $installment = BookingInstallment::factory()->for($schedule, 'paymentSchedule')->create([
        'amount_baisa' => $amountBaisa,
        'state' => BookingInstallmentState::Paid,
        'paid_at' => now(),
    ]);

    return Payment::factory()->for($installment, 'bookingInstallment')->create([
        'amount_baisa' => $amountBaisa,
        'state' => PaymentState::Paid,
        'paid_at' => now(),
        'provider_session_id' => 'checkout_session_'.$amountBaisa,
        'provider_payment_id' => 'payment_123',
        'provider_invoice' => 'invoice_123',
    ]);
}
