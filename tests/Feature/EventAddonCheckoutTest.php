<?php

use App\Actions\CancelEvent;
use App\Enums\BookingInstallmentState;
use App\Enums\EventCancellationStatus;
use App\Enums\PaymentState;
use App\Exceptions\IdempotencyConflict;
use App\Filament\Pages\ManageEventAddonSettings;
use App\Filament\Resources\EventAddonRefunds\EventAddonRefundResource;
use App\Filament\Resources\Events\EventResource;
use App\Filament\Resources\Events\Pages\ViewEvent;
use App\Filament\Resources\Events\RelationManagers\AddonsRelationManager;
use App\Jobs\ProcessEventCancellation;
use App\Models\WebhookDelivery;
use App\Modules\Events\Models\Booking;
use App\Modules\Events\Models\BookingFamilyMember;
use App\Modules\Events\Models\BookingInstallment;
use App\Modules\Events\Models\BookingPaymentSchedule;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventAddon;
use App\Modules\Events\Models\EventAddonOrderLine;
use App\Modules\Events\Models\EventAddonPolicy;
use App\Modules\Events\Models\EventAddonRule;
use App\Modules\Events\Services\EventAddonCheckout;
use App\Modules\Events\Services\EventAddonPayments;
use App\Modules\Events\Services\EventAddonRefunds;
use App\Modules\Events\Settings\EventAddonSettings;
use App\Modules\Events\States\Booking\Approved;
use App\Modules\Finance\Actions\RecordThawaniSettlement;
use App\Modules\Finance\Contracts\PaymentService;
use App\Modules\Finance\Data\Payments\PaymentCheckoutData;
use App\Modules\Finance\Data\Payments\PaymentRefundData;
use App\Modules\Finance\Data\Payments\PaymentVerificationData;
use App\Modules\Finance\Models\FinancialEvent;
use App\Modules\Finance\Models\Payment;
use App\Modules\Identity\Models\Customer;
use App\Modules\Identity\Models\FamilyMember;
use App\Modules\Identity\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

beforeEach(function (): void {
    config(['byruhaa.uchat.webhook_url' => null, 'byruhaa.uchat.webhook_bearer_token' => null, 'byruhaa.uchat.webhook_signing_secret' => null]);
});

function eventAddonFixture(bool $paid = true): array
{
    $customer = Customer::factory()->create();
    $event = Event::factory()->create(['requires_contract' => false, 'price_baisa' => 4900]);
    $booking = Booking::factory()->for($event)->for($customer)->create(['state' => Approved::$name, 'total_baisa' => 4900]);
    $booking->forceFill(['contract_required' => false])->save();
    $members = FamilyMember::factory()->count(2)->for($customer)->create();
    $participants = $members->map(fn ($member) => BookingFamilyMember::factory()->for($booking)->for($member)->create());
    $schedule = BookingPaymentSchedule::factory()->for($booking)->create(['total_baisa' => 4900]);
    BookingInstallment::factory()->for($schedule, 'paymentSchedule')->create([
        'state' => $paid ? BookingInstallmentState::Paid : BookingInstallmentState::Pending,
        'amount_baisa' => 4900,
        'paid_at' => $paid ? now() : null,
    ]);
    $policy = EventAddonPolicy::query()->create(['event_id' => $event->id, 'enabled' => true, 'sales_close_at' => now()->addHour()]);
    $addon = EventAddon::query()->create(['event_id' => $event->id, 'code' => 'bed', 'name' => 'Bed', 'unit_price_baisa' => 4900, 'capacity' => 1, 'enabled' => true]);

    return [$booking, $participants, $policy, $addon];
}

test('event addon defaults are disabled with a 45 minute grace period', function (): void {
    $settings = app(EventAddonSettings::class);
    expect($settings->enabled)->toBeFalse()->and($settings->checkout_minutes)->toBe(45);
});

test('event addon checkout reserves one seat by participant and freezes price with idempotent replay', function (): void {
    $this->travelTo(now()->startOfSecond());
    [$booking, $participants, $policy, $addon] = eventAddonFixture();
    $settings = app(EventAddonSettings::class);
    $settings->enabled = true;
    $service = new EventAddonCheckout($settings);
    $quote = $service->add($booking, $participants[0]->id, $addon->id);
    expect($quote['valid'])->toBeTrue()->and($quote['total_baisa'])->toBe(4900);
    $order = $service->reserve($booking, 'first', $quote['revision'], $quote['quote_hash']);
    expect($order->total_baisa)->toBe(4900)
        ->and($order->lines->count())->toBe(1)
        ->and($order->expires_at->equalTo(now()->addMinutes(45)))->toBeTrue();
    $replayed = $service->reserve($booking, 'first', $quote['revision'], $quote['quote_hash']);
    expect($replayed->id)->toBe($order->id);
    expect(fn () => $service->reserve($booking, 'first', $quote['revision'] + 1, $quote['quote_hash']))->toThrow(IdempotencyConflict::class);
    $addon->update(['unit_price_baisa' => 9000]);
    expect($order->fresh()->lines->first()->unit_price_baisa)->toBe(4900);
    $secondQuote = $service->add($booking, $participants[1]->id, $addon->id);
    expect($secondQuote['valid'])->toBeFalse();
    expect(fn () => $service->reserve($booking, 'second', $secondQuote['revision'], $secondQuote['quote_hash']))->toThrow(ValidationException::class);
    expect(EventAddonOrderLine::query()->where('active_claim', true)->count())->toBe(1);
    expect($booking->fresh()->total_baisa)->toBe(4900);
});

test('event addon policy refuses unpaid bookings and booking references of other customers', function (): void {
    [$booking, $participants, $policy, $addon] = eventAddonFixture(false);
    $settings = app(EventAddonSettings::class);
    $settings->enabled = true;
    $service = new EventAddonCheckout($settings);
    expect($service->eligibility($booking))->toBe('booking_not_fully_paid');
    expect(fn () => $service->add($booking, $participants[0]->id, $addon->id))->toThrow(ValidationException::class);
    expect(fn () => $service->booking(Customer::factory()->create()->id, $booking->reference))->toThrow(ModelNotFoundException::class);
});

test('event addon checkout respects the sale cutoff but preserves an existing reservation grace period', function (): void {
    $this->travelTo(now()->startOfSecond());
    [$booking, $participants, $policy, $addon] = eventAddonFixture();
    $settings = app(EventAddonSettings::class);
    $settings->enabled = true;
    $service = new EventAddonCheckout($settings);
    $policy->update(['checkout_minutes' => 12, 'sales_close_at' => now()->addMinutes(2)]);
    $quote = $service->add($booking, $participants[0]->id, $addon->id);
    $order = $service->reserve($booking, 'grace', $quote['revision'], $quote['quote_hash']);
    $this->travel(3)->minutes();
    expect($service->eligibility($booking->fresh()))->toBe('addons_sales_closed')
        ->and($order->fresh()->expires_at->isFuture())->toBeTrue();
    expect(fn () => $service->add($booking, $participants[1]->id, $addon->id))->toThrow(ValidationException::class);
});

test('event addons enforce participant-specific mutually exclusive choices and stale pricing at checkout', function (): void {
    $this->travelTo(now()->startOfSecond());
    [$booking, $participants, $policy, $addon] = eventAddonFixture();
    $settings = app(EventAddonSettings::class);
    $settings->enabled = true;
    $service = new EventAddonCheckout($settings);
    $trip = EventAddon::query()->create(['event_id' => $booking->event_id, 'code' => 'trip', 'name' => 'Trip', 'unit_price_baisa' => 14900, 'enabled' => true]);
    EventAddonRule::query()->create(['event_addon_id' => $trip->id, 'related_event_addon_id' => $addon->id, 'type' => 'excludes']);
    $service->add($booking, $participants[0]->id, $addon->id);
    $quote = $service->add($booking, $participants[0]->id, $trip->id);
    expect($quote['valid'])->toBeFalse();
    $tripLine = collect($quote['lines'])->firstWhere('addon_id', $trip->id);
    $quote = $service->remove($booking, $tripLine['id']);
    expect($quote['valid'])->toBeTrue();
    $addon->update(['unit_price_baisa' => 5000]);
    expect(fn () => $service->reserve($booking, 'changed', $quote['revision'], $quote['quote_hash']))->toThrow(IdempotencyConflict::class);
});

test('UChat addon API scopes catalog cart checkout and orders to the guardian', function (): void {
    [$booking, $participants, $policy, $addon] = eventAddonFixture();
    $settings = app(EventAddonSettings::class);
    $settings->enabled = true;
    $settings->save();
    $booking->customer->update(['phone_number' => '+96891234567']);
    config(['byruhaa.uchat.api_token' => 'addon-test', 'byruhaa.uchat.owner_key_secret' => 'addon-owner-test']);
    $login = $this->withToken('addon-test')->withHeader('X-WhatsApp-Phone', '91234567');
    $prefix = '/api/v1/integrations/uchat';
    $path = $prefix.'/bookings/'.$booking->reference;
    $login->getJson($path.'/addons')->assertOk()->assertJsonPath('data.eligible', true)->assertJsonPath('data.participants.0.addons.0.amount_baisa', 4900);
    $quote = $login->putJson($path.'/addon-cart/items', ['booking_family_member_id' => $participants[0]->id, 'addon_id' => $addon->id])->assertOk()->json('data');
    $result = $login->postJson($path.'/addon-orders', ['idempotency_key' => 'addon-api', 'cart_revision' => $quote['revision'], 'quote_hash' => $quote['quote_hash']])->assertCreated()->assertJsonPath('data.total_baisa', 4900);
    $ref = $result->json('data.reference');
    $login->getJson($prefix.'/addon-orders/'.$ref)->assertOk();
    Customer::factory()->create(['phone_number' => '+96892345678']);
    $this->withHeader('X-WhatsApp-Phone', '92345678')->getJson($prefix.'/addon-orders/'.$ref)->assertNotFound();
    $this->getJson($path.'/addons')->assertNotFound();
});

test('addon payment uses independent subject, verified confirmation and a single refund against original payment', function (): void {
    [$booking, $participants, $policy, $addon] = eventAddonFixture();
    $settings = app(EventAddonSettings::class);
    $settings->enabled = true;
    $settings->save();
    $checkout = new EventAddonCheckout($settings);
    $quote = $checkout->add($booking, $participants[0]->id, $addon->id);
    $order = $checkout->reserve($booking, 'payment-test', $quote['revision'], $quote['quote_hash']);
    $gateway = Mockery::mock(PaymentService::class);
    $gateway->shouldReceive('initiate')->once()->with(Mockery::on(fn ($request) => $request->subjectType === 'event_addon_order' && $request->subjectReference === $order->reference && $request->amountBaisa === 4900))
        ->andReturn(new PaymentCheckoutData('test-payment-1', 'pending', 'https://checkout.example.test/session', 4900, 'OMR', 'fake-session', $order->expires_at));
    $gateway->shouldReceive('refundPayment')->once()->with('test-payment-1', 4900, 'Guardian cancellation', Mockery::type('string'))
        ->andReturn(new PaymentRefundData('test-payment-1', 'fake-refund', 'succeeded', 4900, 'OMR'));
    $this->app->instance(PaymentService::class, $gateway);
    $payments = app(EventAddonPayments::class);
    expect($payments->initiate($order)->checkoutUrl)->toContain('checkout.example.test');
    expect($payments->initiate($order->fresh())->paymentReference)->toBe('test-payment-1');
    $verification = new PaymentVerificationData('event_addon_order', $order->reference, 'test-payment-1', 4900, 'OMR', 'paid', 'fake-session', 'fake-paid', null);
    $payments->confirm($verification);
    $payments->confirm($verification);
    expect($order->fresh()->status)->toBe('paid')->and($order->fresh()->lines->first()->active_claim)->toBeTrue();
    expect(FinancialEvent::query()->where('event_key', 'event-addon-payment:test-payment-1')->count())->toBe(1);
    $staff = User::factory()->create();
    $staff->givePermissionTo(Permission::findOrCreate('Update:PaymentRefund', 'web'));
    $refunds = app(EventAddonRefunds::class);
    $request = $refunds->request($order->fresh(), [$order->lines->first()->id], 'Guardian cancellation', 'refund-test');
    expect($request->status)->toBe('pending_review')->and($request->requested_baisa)->toBe(4900);
    $done = $refunds->approve($request, $staff);
    expect($done->status)->toBe('refunded')->and($order->fresh()->status)->toBe('refunded')
        ->and($order->fresh()->lines->first()->active_claim)->toBeNull();
    expect($refunds->approve($done, $staff)->status)->toBe('refunded');
    expect(FinancialEvent::query()->where('event_key', 'event-addon-refund:'.$request->id)->count())->toBe(1);
});

test('addon expiration releases only a checkout that was never initiated', function (): void {
    [$booking, $participants, $policy, $addon] = eventAddonFixture();
    $settings = app(EventAddonSettings::class);
    $settings->enabled = true;
    $settings->save();
    $checkout = new EventAddonCheckout($settings);
    $quote = $checkout->add($booking, $participants[0]->id, $addon->id);
    $order = $checkout->reserve($booking, 'expiry-test', $quote['revision'], $quote['quote_hash']);
    $this->travel(46)->minutes();
    $gateway = Mockery::mock(PaymentService::class);
    $this->app->instance(PaymentService::class, $gateway);
    app(EventAddonPayments::class)->expire($order);
    expect($order->fresh()->status)->toBe('expired')->and($order->fresh()->lines->first()->active_claim)->toBeNull();
});

test('late verified add-on capture creates exactly one finance review without retaining capacity', function (): void {
    [$booking, $participants, $policy, $addon] = eventAddonFixture();
    $settings = app(EventAddonSettings::class);
    $settings->enabled = true;
    $settings->save();
    $checkout = new EventAddonCheckout($settings);
    $quote = $checkout->add($booking, $participants[0]->id, $addon->id);
    $order = $checkout->reserve($booking, 'late-test', $quote['revision'], $quote['quote_hash']);
    $this->travel(46)->minutes();
    $gateway = Mockery::mock(PaymentService::class);
    $this->app->instance(PaymentService::class, $gateway);
    $payments = app(EventAddonPayments::class);
    $verification = new PaymentVerificationData('event_addon_order', $order->reference, 'late-payment-1', 4900, 'OMR', 'paid', 'fake-session', 'fake-paid', null);
    $payments->confirm($verification);
    $payments->confirm($verification);
    $order->refresh();
    expect($order->status)->toBe('refund_review_required')
        ->and($order->lines->first()->active_claim)->toBeNull()
        ->and($order->refundRequests()->count())->toBe(1)
        ->and($order->refundRequests()->first()->status)->toBe('pending_review')
        ->and($order->refundRequests()->first()->payment_reference)->toBe('late-payment-1');
});

test('duplicate add-on capture has a separate refund without cancelling the first paid service', function (): void {
    [$booking, $participants, $policy, $addon] = eventAddonFixture();
    $settings = app(EventAddonSettings::class);
    $settings->enabled = true;
    $settings->save();
    $checkout = new EventAddonCheckout($settings);
    $quote = $checkout->add($booking, $participants[0]->id, $addon->id);
    $order = $checkout->reserve($booking, 'duplicate-test', $quote['revision'], $quote['quote_hash']);
    $gateway = Mockery::mock(PaymentService::class);
    $gateway->shouldReceive('refundPayment')->once()->with('duplicated-payment', 4900, 'Duplicate verified payment capture', Mockery::type('string'))
        ->andReturn(new PaymentRefundData('duplicated-payment', 'duplicate-refund', 'succeeded', 4900, 'OMR'));
    $this->app->instance(PaymentService::class, $gateway);
    $payments = app(EventAddonPayments::class);
    $payments->confirm(new PaymentVerificationData('event_addon_order', $order->reference, 'original-payment', 4900, 'OMR', 'paid', 'fake-session', 'fake-paid', null));
    $duplicate = new PaymentVerificationData('event_addon_order', $order->reference, 'duplicated-payment', 4900, 'OMR', 'paid', 'fake-session2', 'fake-paid2', null);
    $payments->confirm($duplicate);
    $payments->confirm($duplicate);
    $refund = $order->refundRequests()->sole();
    expect($refund->payment_reference)->toBe('duplicated-payment')->and($refund->lines()->count())->toBe(0);
    $staff = User::factory()->create();
    $staff->givePermissionTo(Permission::findOrCreate('Update:PaymentRefund', 'web'));
    app(EventAddonRefunds::class)->approve($refund, $staff);
    expect($order->fresh()->status)->toBe('paid')
        ->and($order->fresh()->lines->first()->active_claim)->toBeTrue()
        ->and($refund->fresh()->status)->toBe('refunded')
        ->and($order->fresh()->payment_reference)->toBe('original-payment');
});

test('whole event cancellation automatically refunds verified add-on payment and releases unpaid reservations', function (): void {
    Queue::fake();
    Http::preventStrayRequests();
    config(['payments.default' => 'thawani', 'thawani.mode' => 'test', 'thawani.test.secret_key' => 'test_secret_key', 'thawani.test.publishable_key' => 'test_publishable_key', 'thawani.test.base_url' => 'https://uatcheckout.thawani.om/api/v1']);
    Http::fake([
        'https://uatcheckout.thawani.om/api/v1/refunds' => Http::response(['success' => true, 'data' => ['refund_id' => 'refund_addon_cancelled', 'status' => 'succeeded']]),
    ]);
    [$booking, $participants, $policy, $addon] = eventAddonFixture();
    $addon->update(['capacity' => 2]);
    $settings = app(EventAddonSettings::class);
    $settings->enabled = true;
    $settings->save();
    $checkout = new EventAddonCheckout($settings);
    $quote = $checkout->add($booking, $participants[0]->id, $addon->id);
    $paidOrder = $checkout->reserve($booking, 'cancel-paid', $quote['revision'], $quote['quote_hash']);
    $payment = Payment::query()->create([
        'subject_type' => 'event_addon_order', 'subject_reference' => $paidOrder->reference,
        'amount_baisa' => 4900, 'currency' => 'OMR', 'state' => PaymentState::Paid,
        'provider_payment_id' => 'fake-addon-payment', 'verified_at' => now(), 'paid_at' => now(),
    ]);
    app(EventAddonPayments::class)->confirm(new PaymentVerificationData('event_addon_order', $paidOrder->reference, $payment->reference, 4900, 'OMR', 'paid', null, 'fake-addon-payment', null));
    $quote = $checkout->add($booking, $participants[1]->id, $addon->id);
    $unpaidOrder = $checkout->reserve($booking, 'cancel-unpaid', $quote['revision'], $quote['quote_hash']);
    $cancellation = app(CancelEvent::class)->execute($booking->event, 'Cancelled whole event');
    app()->call([new ProcessEventCancellation($cancellation->id), 'handle']);
    expect($paidOrder->fresh()->status)->toBe('refunded')
        ->and($payment->fresh()->state)->toBe(PaymentState::Refunded)
        ->and($unpaidOrder->fresh()->status)->toBe('expired')
        ->and($cancellation->fresh()->status)->toBe(EventCancellationStatus::Completed)
        ->and($cancellation->fresh()->refunded_amount_baisa)->toBe(4900)
        ->and(EventAddonOrderLine::query()->where('active_claim', true)->count())->toBe(0);
    app()->call([new ProcessEventCancellation($cancellation->id), 'handle']);
    Http::assertSentCount(1);
});

test('guardian web add-on page is authenticated and scoped to booking owner', function (): void {
    [$booking, $participants, $policy, $addon] = eventAddonFixture();
    $settings = app(EventAddonSettings::class);
    $settings->enabled = true;
    $settings->save();
    $url = route('customer.bookings.addons', ['reference' => $booking->reference]);
    $this->actingAs($booking->customer, 'customer')->get($url)->assertOk()->assertSee('Bed');
    $this->actingAs(Customer::factory()->create(), 'customer')->get($url)->assertNotFound();
});

test('staff uses existing event and finance permissions to view add-on management', function (): void {
    [$booking, $participants, $policy, $addon] = eventAddonFixture();
    $staff = User::factory()->create();
    $this->actingAs($staff, 'web');
    $eventPage = ViewEvent::class;
    $manager = AddonsRelationManager::class;
    Livewire::test($manager, ['ownerRecord' => $booking->event, 'pageClass' => $eventPage])
        ->assertCanSeeTableRecords([$addon])
        ->assertActionVisible(TestAction::make('policy')->table())
        ->callAction(TestAction::make('policy')->table(), ['enabled' => true, 'sales_close_at' => now()->addDay()->format('Y-m-d H:i:s'), 'checkout_minutes' => 35])
        ->assertHasNoActionErrors()
        ->assertActionVisible(TestAction::make('create')->table())
        ->callAction(TestAction::make('create')->table(), ['code' => 'snack', 'name' => 'Snack', 'unit_price_baisa' => 2900, 'capacity' => 20, 'enabled' => true, 'position' => 1])
        ->assertHasNoActionErrors();
    expect($policy->fresh()->checkout_minutes)->toBe(35)
        ->and(EventAddon::query()->where('event_id', $booking->event_id)->where('code', 'snack')->sole()->unit_price_baisa)->toBe(2900);
    $this->get(ManageEventAddonSettings::getUrl())->assertOk();
    $this->get(EventAddonRefundResource::getUrl('index'))->assertOk();
    $staff->syncRoles([]);
    $staff->syncPermissions([Permission::findOrCreate('View:Event', 'web')]);
    expect($manager::canViewForRecord($booking->event, $eventPage))->toBeTrue();
    expect(EventResource::canEdit($booking->event))->toBeFalse();
    expect(ManageEventAddonSettings::canAccess())->toBeFalse();
    expect(EventAddonRefundResource::canViewAny())->toBeFalse();
});

test('a prerequisite cannot be refunded while a dependent service remains allocated', function (): void {
    [$booking, $participants, $policy, $addon] = eventAddonFixture();
    $settings = app(EventAddonSettings::class);
    $settings->enabled = true;
    $settings->save();
    $dependent = EventAddon::query()->create(['event_id' => $booking->event_id, 'code' => 'breakfast', 'name' => 'Breakfast', 'unit_price_baisa' => 2900, 'enabled' => true]);
    EventAddonRule::query()->create(['event_addon_id' => $dependent->id, 'related_event_addon_id' => $addon->id, 'type' => 'requires']);
    $checkout = new EventAddonCheckout($settings);
    $checkout->add($booking, $participants[0]->id, $addon->id);
    $quote = $checkout->add($booking, $participants[0]->id, $dependent->id);
    $order = $checkout->reserve($booking, 'dependent-test', $quote['revision'], $quote['quote_hash']);
    app(EventAddonPayments::class)->confirm(new PaymentVerificationData('event_addon_order', $order->reference, 'dependent-payment', 7800, 'OMR', 'paid', null, null, null));
    $order->refresh();
    $prerequisite = $order->lines()->where('event_addon_id', $addon->id)->sole();
    $refunds = app(EventAddonRefunds::class);
    expect(fn () => $refunds->request($order, [$prerequisite->id], 'Unlink prerequisite', 'invalid-refund'))->toThrow(ValidationException::class);
    $valid = $refunds->request($order, $order->lines()->pluck('id')->all(), 'Both services', 'valid-refund');
    expect($valid->status)->toBe('pending_review')->and($valid->requested_baisa)->toBe(7800);
});

test('signed outbound records and real Thawani verification use the independent add-on subject', function (): void {
    Queue::fake();
    Http::preventStrayRequests();
    config([
        'payments.default' => 'thawani', 'thawani.mode' => 'test',
        'thawani.test.secret_key' => 'test_secret_key', 'thawani.test.publishable_key' => 'test_publishable_key',
        'thawani.test.base_url' => 'https://uatcheckout.thawani.om/api/v1',
        'thawani.test.checkout_base_url' => 'https://uatcheckout.thawani.om/pay',
        'byruhaa.uchat.webhook_url' => 'https://example.test/webhook',
        'byruhaa.uchat.webhook_bearer_token' => 'synthetic-test',
        'byruhaa.uchat.webhook_signing_secret' => 'synthetic-signature',
        'byruhaa.admin_integration.outbound_events_enabled' => true,
    ]);
    Http::fake([
        'https://uatcheckout.thawani.om/api/v1/checkout/session' => Http::response(['success' => true, 'data' => ['session_id' => 'addon_checkout_test', 'invoice' => 'INV-ADDON']]),
        'https://uatcheckout.thawani.om/api/v1/checkout/session/addon_checkout_test' => function () {
            $payment = Payment::query()->where('subject_type', 'event_addon_order')->sole();

            return Http::response(['success' => true, 'data' => [
                'session_id' => 'addon_checkout_test', 'client_reference_id' => $payment->reference, 'payment_status' => 'paid',
                'total_amount' => 4900, 'currency' => 'OMR', 'payment_id' => 'provider-addon-paid', 'invoice' => 'INV-ADDON',
            ]]);
        },
    ]);
    [$booking, $participants, $policy, $addon] = eventAddonFixture();
    $settings = app(EventAddonSettings::class);
    $settings->enabled = true;
    $settings->save();
    $checkout = new EventAddonCheckout($settings);
    $quote = $checkout->add($booking, $participants[0]->id, $addon->id);
    $order = $checkout->reserve($booking, 'real-fake-gateway', $quote['revision'], $quote['quote_hash']);
    $session = app(EventAddonPayments::class)->initiate($order);
    $payment = Payment::query()->where('reference', $session->paymentReference)->sole();
    $this->postJson(route('api.webhooks.thawani'), ['client_reference_id' => $payment->reference, 'event' => 'checkout.paid'])->assertOk();
    $this->postJson(route('api.webhooks.thawani'), ['client_reference_id' => $payment->reference, 'event' => 'checkout.paid'])->assertOk();
    expect($order->fresh()->status)->toBe('paid')->and($payment->fresh()->state)->toBe(PaymentState::Paid);
    $delivery = WebhookDelivery::query()->where('event', 'event_addon_order.paid')->sole();
    expect(data_get($delivery->payload, 'domain'))->toBe('events')
        ->and(data_get($delivery->payload, 'data.order.reference'))->toBe($order->reference)
        ->and(data_get($delivery->payload, 'data.order.paid_baisa'))->toBe(4900)
        ->and(data_get($delivery->payload, 'data.order.checkout_url'))->toBeNull()
        ->and(data_get($delivery->payload, 'delivery_id'))->toBe($delivery->id);
    $staff = User::factory()->create();
    $staff->givePermissionTo(Permission::findOrCreate('Create:ThawaniSettlement', 'web'));
    $settlement = app(RecordThawaniSettlement::class)->execute(
        'synthetic-statement', [['kind' => 'payment', 'reference' => 'provider-addon-paid', 'amount_baisa' => 4900]],
        100, 4800, 'synthetic-statement.pdf', $staff->id, Carbon::now(),
    );
    expect($settlement->gross_baisa)->toBe(4900)->and($settlement->bank_net_baisa)->toBe(4800);
});

test('guardian Livewire refund form sends a request and cannot use another booking order', function (): void {
    [$booking, $participants, $policy, $addon] = eventAddonFixture();
    $settings = app(EventAddonSettings::class);
    $settings->enabled = true;
    $settings->save();
    $checkout = new EventAddonCheckout($settings);
    $quote = $checkout->add($booking, $participants[0]->id, $addon->id);
    $order = $checkout->reserve($booking, 'web-refund-test', $quote['revision'], $quote['quote_hash']);
    app(EventAddonPayments::class)->confirm(new PaymentVerificationData('event_addon_order', $order->reference, 'web-payment', 4900, 'OMR', 'paid', null, null, null));
    $this->actingAs($booking->customer, 'customer');
    $component = Livewire::test('pages::customer.bookings.addons', ['reference' => $booking->reference]);
    $component->set('refundLines.'.$order->id, [$order->lines()->sole()->id])
        ->set('refundReasons.'.$order->id, 'Synthetic cancellation')
        ->call('requestRefund', $order->reference)->assertHasNoErrors();
    expect($order->refundRequests()->sole()->status)->toBe('pending_review');
    $this->actingAs(Customer::factory()->create(), 'customer');
    expect(fn () => Livewire::test('pages::customer.bookings.addons', ['reference' => $booking->reference]))->toThrow(ModelNotFoundException::class);
});
