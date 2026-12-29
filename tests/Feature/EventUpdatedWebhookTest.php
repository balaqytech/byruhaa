<?php

use App\Filament\Resources\Discounts\Pages\CreateDiscount;
use App\Filament\Resources\Discounts\Pages\EditDiscount;
use App\Filament\Resources\Discounts\Pages\ListDiscounts;
use App\Filament\Resources\Events\Pages\EditEvent;
use App\Models\WebhookDelivery;
use App\Modules\Events\Models\Discount;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventPriceTier;
use App\Modules\Identity\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

beforeEach(function (): void {
    Queue::fake();
    config([
        'byruhaa.admin_integration.outbound_events_enabled' => true,
        'byruhaa.uchat.webhook_url' => 'https://receiver.test/byruhaa',
        'byruhaa.uchat.webhook_bearer_token' => 'outbound-test',
        'byruhaa.uchat.webhook_signing_secret' => 'signing-test',
    ]);
    $this->actingAs(User::factory()->create(), 'web');
});

test('staff parent and early bird changes emit separately, unlike no-op saves', function (): void {
    $event = Event::factory()->create(['name' => 'Original', 'price_baisa' => 10000, 'seat_capacity' => 20]);
    $tier = EventPriceTier::factory()->for($event)->create(['name' => 'Early bird', 'price_baisa' => 3000, 'seat_capacity' => 3]);

    $page = Livewire::test(EditEvent::class, ['record' => $event->getRouteKey()]);
    $page->call('save', false)->assertHasNoFormErrors();
    expect(WebhookDelivery::query()->where('event', 'event.updated')->pluck('payload')->all())->toBe([]);

    $page->fillForm(['name' => 'Renamed'])->call('save', false)->assertHasNoFormErrors();
    $first = WebhookDelivery::query()->where('event', 'event.updated')->sole();
    expect($first->payload['data']['changed_fields'])->toBe(['name', 'slug']);

    $tierKey = array_key_first($page->get('data.priceTiers'));
    $page->set("data.priceTiers.{$tierKey}.price", '4.000')->call('save', false)->assertHasNoFormErrors();
    $second = WebhookDelivery::query()->where('event', 'event.updated')->latest('id')->firstOrFail();

    expect($tier->refresh()->price_baisa)->toBe(4000)
        ->and(WebhookDelivery::query()->where('event', 'event.updated')->count())->toBe(2)
        ->and($second->id)->not->toBe($first->id)
        ->and($second->payload['data']['changed_fields'])->toBe(['price_tiers'])
        ->and($second->payload['data']['event']['price_tiers'][0]['price_baisa'])->toBe(4000);
});

test('staff discount relation changes record final discount state and roll back atomically', function (): void {
    $event = Event::factory()->create();
    $discount = Discount::factory()->for($event)->create(['amount_baisa' => 1000]);
    $manager = fn () => Livewire::test(EditDiscount::class, ['record' => $discount->getRouteKey()]);

    $manager()->fillForm(['amount' => '2.500'])->call('save', false)->assertHasNoFormErrors();
    $first = WebhookDelivery::query()->where('event', 'event.updated')->sole();
    expect($first->payload['data']['changed_fields'])->toBe(['discounts'])
        ->and($first->payload['data']['event']['discounts'][0]['amount_baisa'])->toBe(2500);

    DB::beginTransaction();
    try {
        $manager()->callAction(TestAction::make('delete'))->assertHasNoActionErrors();
        expect(WebhookDelivery::query()->where('event', 'event.updated')->count())->toBe(2)
            ->and(WebhookDelivery::query()->where('event', 'event.updated')->latest('id')->firstOrFail()->payload['data']['event']['discounts'])->toBe([]);
    } finally {
        DB::rollBack();
    }

    expect($discount->fresh())->not->toBeNull()
        ->and(WebhookDelivery::query()->where('event', 'event.updated')->count())->toBe(1);
});

test('creating, moving and bulk deleting an event discount notify affected events', function (): void {
    $former = Event::factory()->create();
    $latter = Event::factory()->create();

    Livewire::test(CreateDiscount::class)
        ->fillForm(['event_id' => $former->id, 'name' => 'Event-only discount', 'amount' => '1.000'])
        ->call('create')
        ->assertHasNoFormErrors();
    $discount = Discount::query()->where('name', 'Event-only discount')->sole();
    expect(WebhookDelivery::query()->where('event', 'event.updated')->sole()->webhookable_id)->toBe($former->id);

    Livewire::test(EditDiscount::class, ['record' => $discount->getRouteKey()])
        ->fillForm(['event_id' => $latter->id, 'amount' => '1.000'])
        ->call('save', false)
        ->assertHasNoFormErrors();
    expect(WebhookDelivery::query()->where('event', 'event.updated')->orderBy('id')->pluck('webhookable_id')->all())
        ->toBe([$former->id, $former->id, $latter->id]);

    $this->actingAs(User::factory()->admin()->create(), 'web');
    Livewire::test(ListDiscounts::class)
        ->callTableBulkAction('delete', [$discount])
        ->assertHasNoActionErrors();
    expect($discount->fresh())->toBeNull()
        ->and(WebhookDelivery::query()->where('event', 'event.updated')->latest('id')->firstOrFail()->payload['data']['event']['discounts'])->toBe([]);
});

test('staff marketing priority changes are validated and delivered as event updates', function (): void {
    $event = Event::factory()->create();
    $page = Livewire::test(EditEvent::class, ['record' => $event->getRouteKey()]);

    $page->fillForm(['priority' => -1])->call('save', false)->assertHasFormErrors(['priority']);
    expect($event->refresh()->priority)->toBe(0);

    $page->fillForm(['priority' => 250])->call('save', false)->assertHasNoFormErrors();
    $delivery = WebhookDelivery::query()->where('event', 'event.updated')->sole();
    expect($event->refresh()->priority)->toBe(250)
        ->and($delivery->payload['data']['changed_fields'])->toBe(['priority'])
        ->and($delivery->payload['data']['event']['priority'])->toBe(250);

    $page->call('save', false)->assertHasNoFormErrors();
    expect(WebhookDelivery::query()->where('event', 'event.updated')->count())->toBe(1);
});
