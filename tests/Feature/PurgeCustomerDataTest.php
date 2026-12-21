<?php

use App\Modules\Events\Models\Booking;
use App\Modules\Identity\Models\Customer;
use App\Modules\Identity\Models\FamilyMember;
use App\Modules\Identity\Models\MinorProfile;
use App\Modules\Store\Models\Order;
use Illuminate\Support\Facades\DB;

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

it('preserves active checkout, minor accounts, and accounting links even on unpaid orders', function (): void {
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

    $this->artisan('customers:purge', ['customer' => $customer->id, '--apply' => true])->assertSuccessful();

    expect($clean->fresh())->toBeNull()
        ->and($pending->fresh())->not->toBeNull()
        ->and($accounted->fresh())->not->toBeNull()
        ->and($minor->fresh())->not->toBeNull()
        ->and($customer->fresh())->not->toBeNull();
    $this->assertDatabaseHas('ledger_transactions', ['reference' => 'purge-test']);
});
