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
use Illuminate\Support\Facades\DB;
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
