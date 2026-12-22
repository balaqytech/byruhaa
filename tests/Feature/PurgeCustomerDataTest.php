<?php

use App\Enums\PaymentState;
use App\Modules\Events\Models\Booking;
use App\Modules\Events\Models\BookingFamilyMember;
use App\Modules\Events\Models\BookingInstallment;
use App\Modules\Events\Models\BookingPaymentSchedule;
use App\Modules\Events\Models\EventContract;
use App\Modules\Finance\Models\Payment;
use App\Modules\Finance\Models\Wallet;
use App\Modules\Finance\Models\WalletTopUp;
use App\Modules\Identity\Models\Customer;
use App\Modules\Identity\Models\FamilyMember;
use App\Modules\Identity\Models\MinorProfile;
use App\Modules\Store\Models\Order;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

it('previews by default and purges an eligible customer only with apply', function (): void {
    $customer = Customer::factory()->create();
    $family = FamilyMember::factory()->for($customer)->create();
    $booking = Booking::factory()->for($customer)->create();
    $order = Order::factory()->create(['customer_id' => $customer->id, 'status' => 'expired']);
    $other = Customer::factory()->create();

    $this->artisan('customers:purge', ['customer' => $customer->id])
        ->expectsOutputToContain('Dry run.')
        ->assertSuccessful();

    expect($customer->fresh())->not->toBeNull()
        ->and($booking->fresh())->not->toBeNull()
        ->and($order->fresh())->not->toBeNull();

    $this->artisan('customers:purge', ['customer' => $customer->id, '--apply' => true])->assertSuccessful();

    expect($customer->fresh())->toBeNull()
        ->and($family->fresh())->toBeNull()
        ->and($booking->fresh())->toBeNull()
        ->and($order->fresh())->toBeNull()
        ->and($other->fresh())->not->toBeNull();
});

it('blocks the entire purge if any accounting history exists', function (): void {
    $customer = Customer::factory()->create();
    $minor = MinorProfile::factory()->for(FamilyMember::factory()->for($customer))->create();
    $clean = Booking::factory()->for($customer)->create();
    $pending = Order::factory()->create(['customer_id' => $customer->id]);
    $accounted = Order::factory()->create(['customer_id' => $customer->id, 'status' => 'expired']);
    DB::table('ledger_transactions')->insert([
        'reference' => 'purge-test',
        'source_type' => 'store_order',
        'source_id' => $accounted->id,
        'description' => 'Existing ledger entry',
        'occurred_at' => now(),
        'total_baisa' => 100,
    ]);

    $this->artisan('customers:purge', ['customer' => $customer->id, '--apply' => true])->assertFailed();

    expect($clean->fresh())->not->toBeNull()
        ->and($pending->fresh())->not->toBeNull()
        ->and($accounted->fresh())->not->toBeNull()
        ->and($minor->fresh())->not->toBeNull()
        ->and($customer->fresh())->not->toBeNull();
    $this->assertDatabaseHas('ledger_transactions', ['reference' => 'purge-test']);
});

it('purges approved bookings, unpaid installments, signed contracts, empty minor wallets and unpaid orders', function (): void {
    Storage::fake('local');
    $customer = Customer::factory()->create();
    $family = FamilyMember::factory()->for($customer)->create();
    $minor = MinorProfile::factory()->for($family)->create();
    $wallet = Wallet::query()->create(['minor_profile_id' => $minor->id]);
    $booking = Booking::factory()->for($customer)->create(['state' => 'approved']);
    $schedule = BookingPaymentSchedule::factory()->for($booking)->create();
    $installment = BookingInstallment::factory()->for($schedule, 'paymentSchedule')->create();
    $payment = Payment::factory()->for($installment, 'bookingInstallment')->create(['state' => PaymentState::Pending]);
    $participant = BookingFamilyMember::factory()->for($booking)->for($family)->create();
    $contract = EventContract::factory()->for($participant, 'bookingFamilyMember')->create(['state' => 'signed', 'signed_at' => now()]);
    $path = "contracts/signatures/{$contract->id}.png";
    Storage::disk('local')->put($path, 'synthetic signature');
    $contract->update(['signature_path' => $path]);
    $order = Order::factory()->create(['customer_id' => $customer->id, 'minor_profile_id' => $minor->id]);
    $orderPayment = Payment::factory()->create(['booking_installment_id' => null, 'subject_type' => 'store_order', 'subject_reference' => $order->reference, 'state' => PaymentState::Failed]);

    $this->artisan('customers:purge', ['customer' => $customer->id, '--dry-run' => true])->assertSuccessful();
    expect($customer->fresh())->not->toBeNull();
    Storage::disk('local')->assertExists($path);

    $this->artisan('customers:purge', ['customer' => $customer->id, '--apply' => true])->assertSuccessful();
    foreach ([$customer, $family, $minor, $wallet, $booking, $schedule, $installment, $payment, $participant, $contract, $order, $orderPayment] as $record) {
        expect($record->fresh())->toBeNull();
    }
    Storage::disk('local')->assertMissing($path);
});

it('blocks all deletion for any confirmed or refunded booking payment', function (PaymentState $state): void {
    $customer = Customer::factory()->create();
    $unpaid = Booking::factory()->for($customer)->create();
    $booking = Booking::factory()->for($customer)->create();
    $schedule = BookingPaymentSchedule::factory()->for($booking)->create();
    $installment = BookingInstallment::factory()->for($schedule, 'paymentSchedule')->create();
    $payment = Payment::factory()->for($installment, 'bookingInstallment')->create(['state' => $state]);

    $this->artisan('customers:purge', ['customer' => $customer->id, '--apply' => true])
        ->expectsOutputToContain('Purge blocked. No records changed.')
        ->assertFailed();

    expect($unpaid->fresh())->not->toBeNull()
        ->and($customer->fresh())->not->toBeNull()
        ->and($payment->fresh())->not->toBeNull();
})->with([PaymentState::Paid, PaymentState::PartiallyRefunded, PaymentState::Refunded]);

it('blocks an unresolved remote payment even when the local payment is pending or failed', function (PaymentState $state): void {
    $customer = Customer::factory()->create();
    $order = Order::factory()->create(['customer_id' => $customer->id]);
    $payment = Payment::factory()->create(['booking_installment_id' => null, 'subject_type' => 'store_order', 'subject_reference' => $order->reference, 'state' => $state, 'provider_session_id' => 'synthetic-session']);

    $this->artisan('customers:purge', ['customer' => $customer->id, '--apply' => true])->assertFailed();
    expect($customer->fresh())->not->toBeNull()->and($payment->fresh())->not->toBeNull()->and($order->fresh())->not->toBeNull();
})->with([PaymentState::Pending, PaymentState::Failed]);

it('preserves the whole customer when a store payment is confirmed', function (): void {
    $customer = Customer::factory()->create();
    $booking = Booking::factory()->for($customer)->create();
    $order = Order::factory()->create(['customer_id' => $customer->id, 'status' => 'expired']);
    $payment = Payment::factory()->create(['booking_installment_id' => null, 'subject_type' => 'store_order', 'subject_reference' => $order->reference, 'state' => PaymentState::Paid]);

    $this->artisan('customers:purge', ['customer' => $customer->id, '--apply' => true])->assertFailed();
    expect($customer->fresh())->not->toBeNull()->and($booking->fresh())->not->toBeNull()->and($payment->fresh())->not->toBeNull();
});

it('preserves wallet top-up payment history even with an empty wallet', function (): void {
    $customer = Customer::factory()->create();
    $minor = MinorProfile::factory()->for(FamilyMember::factory()->for($customer))->create();
    $wallet = Wallet::query()->create(['minor_profile_id' => $minor->id]);
    $topUp = WalletTopUp::query()->create(['wallet_id' => $wallet->id, 'operation_key' => 'synthetic-topup', 'amount_baisa' => 1000]);
    $payment = Payment::factory()->create(['booking_installment_id' => null, 'subject_type' => 'wallet_topup', 'subject_reference' => $topUp->reference, 'state' => PaymentState::Paid]);

    $this->artisan('customers:purge', ['customer' => $customer->id, '--apply' => true])->assertFailed();
    expect($customer->fresh())->not->toBeNull()->and($wallet->fresh())->not->toBeNull()->and($payment->fresh())->not->toBeNull();
});

it('permits a verified expired checkout but refuses a locally cancelled checkout without verification', function (bool $verified): void {
    $customer = Customer::factory()->create();
    $booking = Booking::factory()->for($customer)->create();
    $schedule = BookingPaymentSchedule::factory()->for($booking)->create();
    $installment = BookingInstallment::factory()->for($schedule, 'paymentSchedule')->create();
    $payment = Payment::factory()->for($installment, 'bookingInstallment')->create([
        'state' => PaymentState::Cancelled,
        'provider_session_id' => 'synthetic-session',
        'provider_payment_status' => 'cancelled',
        'verified_at' => now(),
        'response_payload' => $verified ? ['data' => ['payment_status' => 'expired']] : null,
    ]);

    $command = $this->artisan('customers:purge', ['customer' => $customer->id, '--apply' => true]);
    if ($verified) {
        $command->assertSuccessful()->run();
        expect($customer->fresh())->toBeNull()->and($payment->fresh())->toBeNull();
    } else {
        $command->assertFailed()->run();
        expect($customer->fresh())->not->toBeNull()->and($payment->fresh())->not->toBeNull();
    }
})->with([true, false]);

it('permits a legacy verified Thawani cancellation but not a local cancellation without matching evidence', function (bool $matching): void {
    $customer = Customer::factory()->create();
    $order = Order::factory()->create(['customer_id' => $customer->id, 'status' => 'expired']);
    $payment = Payment::factory()->create([
        'booking_installment_id' => null, 'subject_type' => 'store_order', 'subject_reference' => $order->reference,
        'state' => PaymentState::Cancelled, 'provider_session_id' => 'checkout_legacy',
        'provider_payment_status' => 'cancelled', 'verified_at' => now(),
        'response_payload' => ['success' => true, 'data' => ['session_id' => $matching ? 'checkout_legacy' : 'different_session', 'payment_status' => 'unpaid']],
    ]);
    $command = $this->artisan('customers:purge', ['customer' => $customer->id, '--apply' => true]);
    if ($matching) {
        $command->assertSuccessful()->run();
        expect($customer->fresh())->toBeNull()->and($payment->fresh())->toBeNull();
    } else {
        $command->assertFailed()->run();
        expect($customer->fresh())->not->toBeNull()->and($payment->fresh())->not->toBeNull();
    }
})->with([true, false]);

function purgeCheckoutFixture(string $session = 'checkout_unpaid'): array
{
    config([
        'thawani.mode' => 'test', 'thawani.test.secret_key' => 'synthetic-only',
        'thawani.test.base_url' => 'https://uatcheckout.thawani.om/api/v1',
    ]);
    $customer = Customer::factory()->create();
    $order = Order::factory()->create(['customer_id' => $customer->id]);
    $payment = Payment::factory()->create([
        'booking_installment_id' => null, 'subject_type' => 'store_order', 'subject_reference' => $order->reference,
        'state' => PaymentState::Pending, 'provider_session_id' => $session, 'provider_payment_status' => 'unpaid',
    ]);

    return [$customer, $order, $payment];
}

it('closes an unpaid session only with the explicit preparation option then allows the purge', function (): void {
    [$customer, $order, $payment] = purgeCheckoutFixture();
    $legacy = Payment::factory()->create([
        'booking_installment_id' => null, 'subject_type' => 'store_order', 'subject_reference' => $order->reference,
        'state' => PaymentState::Cancelled, 'provider_session_id' => 'checkout_already_cancelled',
        'provider_payment_status' => 'cancelled', 'verified_at' => now(),
        'response_payload' => ['success' => true, 'data' => ['session_id' => 'checkout_already_cancelled', 'payment_status' => 'unpaid']],
    ]);
    Http::preventStrayRequests();
    Http::fake([
        'https://uatcheckout.thawani.om/api/v1/checkout/session/checkout_unpaid' => Http::response(['success' => true, 'data' => ['session_id' => 'checkout_unpaid', 'payment_status' => 'unpaid', 'client_reference_id' => $payment->reference, 'total_amount' => $payment->amount_baisa]]),
        'https://uatcheckout.thawani.om/api/v1/checkout/checkout_unpaid/cancel' => Http::response(['success' => true]),
    ]);
    $this->artisan('customers:purge', ['customer' => $customer->id, '--dry-run' => true])->assertFailed();
    Http::assertNothingSent();
    $this->artisan('customers:purge', ['customer' => $customer->id, '--close-unpaid-checkouts' => true])->assertSuccessful();
    expect($customer->fresh())->not->toBeNull()
        ->and($order->fresh())->not->toBeNull()
        ->and($payment->fresh()->state)->toBe(PaymentState::Cancelled)
        ->and(data_get($payment->fresh()->response_payload, 'checkout_cancellation.response.success'))->toBeTrue();
    Http::assertSentCount(2);
    $this->artisan('customers:purge', ['customer' => $customer->id, '--dry-run' => true])->assertSuccessful();
    $this->artisan('customers:purge', ['customer' => $customer->id, '--apply' => true])->assertSuccessful();
    expect($customer->fresh())->toBeNull()->and($payment->fresh())->toBeNull()->and($order->fresh())->toBeNull()->and($legacy->fresh())->toBeNull();
    Http::assertSentCount(2);
});

it('never cancels or deletes a session with paid or mismatched gateway verification', function (string $status, string $session): void {
    [$customer, $order, $payment] = purgeCheckoutFixture();
    Http::preventStrayRequests();
    Http::fake(['https://uatcheckout.thawani.om/api/v1/checkout/session/checkout_unpaid' => Http::response(['success' => true, 'data' => ['session_id' => $session, 'payment_status' => $status]])]);
    $this->artisan('customers:purge', ['customer' => $customer->id, '--close-unpaid-checkouts' => true])->assertFailed();
    expect($customer->fresh())->not->toBeNull()->and($payment->fresh()->state)->toBe(PaymentState::Pending);
    Http::assertSentCount(1);
})->with([['paid', 'checkout_unpaid'], ['unpaid', 'different_session'], ['unknown', 'checkout_unpaid']]);

it('does not close a session if cancellation is rejected by Thawani', function (): void {
    [$customer, $order, $payment] = purgeCheckoutFixture();
    Http::preventStrayRequests();
    Http::fake([
        'https://uatcheckout.thawani.om/api/v1/checkout/session/checkout_unpaid' => Http::response(['success' => true, 'data' => ['session_id' => 'checkout_unpaid', 'payment_status' => 'unpaid']]),
        'https://uatcheckout.thawani.om/api/v1/checkout/checkout_unpaid/cancel' => Http::response(['success' => false], 409),
    ]);
    $this->artisan('customers:purge', ['customer' => $customer->id, '--close-unpaid-checkouts' => true])->assertFailed();
    expect($customer->fresh())->not->toBeNull()->and($payment->fresh()->state)->toBe(PaymentState::Pending);
    $this->artisan('customers:purge', ['customer' => $customer->id, '--apply' => true])->assertFailed();
    Http::assertSentCount(2);
});

it('does not contact Thawani when another payment already has confirmed history', function (): void {
    [$customer, $order, $payment] = purgeCheckoutFixture();
    Payment::factory()->create(['booking_installment_id' => null, 'subject_type' => 'store_order', 'subject_reference' => $order->reference, 'state' => PaymentState::Paid]);
    Http::preventStrayRequests();
    Http::fake();
    $this->artisan('customers:purge', ['customer' => $customer->id, '--close-unpaid-checkouts' => true])->assertFailed();
    Http::assertNothingSent();
    expect($payment->fresh()->state)->toBe(PaymentState::Pending);
});

it('preflights all sessions before cancelling any when a second checkout was paid remotely', function (): void {
    [$customer, $order, $payment] = purgeCheckoutFixture();
    $other = Payment::factory()->create([
        'booking_installment_id' => null, 'subject_type' => 'store_order', 'subject_reference' => $order->reference,
        'state' => PaymentState::Pending, 'provider_session_id' => 'checkout_paid_late', 'provider_payment_status' => 'unpaid',
    ]);
    Http::preventStrayRequests();
    Http::fake([
        'https://uatcheckout.thawani.om/api/v1/checkout/session/checkout_unpaid' => Http::response(['success' => true, 'data' => ['session_id' => 'checkout_unpaid', 'payment_status' => 'unpaid']]),
        'https://uatcheckout.thawani.om/api/v1/checkout/session/checkout_paid_late' => Http::response(['success' => true, 'data' => ['session_id' => 'checkout_paid_late', 'payment_status' => 'paid']]),
    ]);
    $this->artisan('customers:purge', ['customer' => $customer->id, '--close-unpaid-checkouts' => true])->assertFailed();
    expect($payment->fresh()->state)->toBe(PaymentState::Pending)->and($other->fresh()->state)->toBe(PaymentState::Pending);
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST');
});
