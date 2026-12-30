<?php

use App\Enums\EventEnrollmentStatus;
use App\Enums\EventStatus;
use App\Modules\Events\Models\Booking;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventInterest;
use App\Modules\Identity\Models\Customer;
use App\Modules\Identity\Models\FamilyMember;
use Illuminate\Support\Facades\DB;

beforeEach(function (): void {
    config([
        'byruhaa.uchat.api_token' => 'legacy-api-test-token',
        'byruhaa.uchat.owner_key_secret' => 'legacy-api-test-owner-secret',
    ]);

    $this->withToken('legacy-api-test-token')->withHeader('X-WhatsApp-Phone', '91234567');
});

test('quran memorization migration creates only an interest-open event with confirmed facts', function () {
    $event = Event::query()->where('slug', 'quran-memorization-2027')->firstOrFail();

    expect($event->name)->toBe('كيف أحفظ القرآن؟')
        ->and($event->status)->toBe(EventStatus::Published)
        ->and($event->enrollment_status)->toBe(EventEnrollmentStatus::InterestOpen)
        ->and($event->landing_page_key)->toBe('quran-memorization-2027')
        ->and($event->canExpressInterest())->toBeTrue()
        ->and($event->canBook())->toBeFalse()
        ->and($event->interest_requires_student)->toBeTrue()
        ->and($event->interest_minimum_grade)->toBe(7)
        ->and($event->interest_maximum_grade)->toBe(12)
        ->and($event->schedule_text)->toContain('٦ يناير ٢٠٢٧', 'من التاسعة ضحى إلى الواحدة ظهرًا')
        ->and($event->starts_at?->toIso8601String())->toBe('2027-01-06T05:00:00+00:00')
        ->and($event->ends_at?->toIso8601String())->toBe('2027-01-06T09:00:00+00:00')
        ->and($event->seat_capacity)->toBe(120)
        ->and($event->priority)->toBe(100)
        ->and($event->price_baisa)->toBe(4900)
        ->and($event->contract_terms_html)->toBeNull()
        ->and($event->booking_approval_mode)->toBeNull()
        ->and($event->discounts()->count())->toBe(0)
        ->and($event->priceTiers()->count())->toBe(0)
        ->and($event->paymentPlans()->count())->toBe(0)
        ->and($event->description_html)->not->toContain('بعد صلاة العصر', 'السعة الصفرية', 'لم تعتمد أيضًا امتيازات التسجيل المبكر')
        ->and($event->description_html)->toContain('المعيار هو الصف الدراسي، لا العمر.', '٩:٠٠ – ١٠:٤٥: الجزء الأول.', 'الساعة ٩:٠٠ صباحًا.', 'لأول ٤٠ مسجّلًا.', 'رسوم الدورة ٤٫٩٠٠ ريالات عُمانية لكل مشارك، ولا خصم عليها.', 'هل سيحفظ القرآن في هذه الدورة؟');
});

test('salma can read the rich course description and express interest without creating a booking', function () {
    $event = Event::query()->where('slug', 'quran-memorization-2027')->firstOrFail();
    Customer::factory()->create(['phone_number' => '+96891234567']);

    $this->getJson(route('api.v1.integrations.uchat.events.show', $event))
        ->assertOk()
        ->assertJsonPath('data.slug', $event->slug)
        ->assertJsonPath('data.description_html', $event->description_html)
        ->assertJsonPath('data.can_express_interest', true)
        ->assertJsonPath('data.can_book', false)
        ->assertJsonPath('data.price_baisa', 4900)
        ->assertJsonPath('data.priority', 100)
        ->assertJsonPath('data.seat_capacity', 120)
        ->assertJsonPath('data.remaining_seats', 120)
        ->assertJsonPath('data.starts_at', '2027-01-06T05:00:00.000000Z')
        ->assertJsonPath('data.ends_at', '2027-01-06T09:00:00.000000Z')
        ->assertJsonPath('data.primary_action.type', 'express_interest')
        ->assertJsonPath('data.contract_terms_html', null);

    $this->putJson('/api/v1/integrations/uchat/event-interests', ['event_slug' => $event->slug, 'contact_consent' => false])
        ->assertUnprocessable();
    $this->putJson('/api/v1/integrations/uchat/event-interests', ['event_slug' => $event->slug, 'contact_consent' => true, 'preferred_contact_channel' => 'whatsapp', 'student_name' => 'طالب تجريبي', 'student_grade' => 7])
        ->assertCreated()
        ->assertJsonPath('data.event.slug', $event->slug);

    expect(EventInterest::query()->whereBelongsTo($event)->count())->toBe(1)
        ->and(Booking::query()->whereBelongsTo($event)->count())->toBe(0);
});

test('a booking cannot be created for the interest-only course', function () {
    $event = Event::query()->where('slug', 'quran-memorization-2027')->firstOrFail();
    $customer = Customer::factory()->create(['phone_number' => '+96891234567']);
    $member = FamilyMember::factory()->for($customer)->create(['birth_date' => now()->subYears(13)]);

    $this->postJson('/api/v1/integrations/uchat/bookings', [
        'event_id' => $event->id,
        'family_member_ids' => [$member->id],
        'idempotency_key' => 'quran-course-interest-not-booking',
    ])->assertUnprocessable();

    expect(Booking::query()->whereBelongsTo($event)->count())->toBe(0);
});

test('quran event seed is idempotent and rollback retains edits and recorded interests', function () {
    $event = Event::query()->where('slug', 'quran-memorization-2027')->firstOrFail();
    $customer = Customer::factory()->create();
    EventInterest::factory()->for($customer)->for($event)->create();
    $event->update(['excerpt' => 'تعديل إدارة الفعالية']);
    $migration = require database_path('migrations/2026_12_28_172500_seed_quran_memorization_2027_event.php');

    $migration->up();
    $migration->down();
    $migration->up();

    expect(DB::table('events')->where('slug', $event->slug)->count())->toBe(1)
        ->and($event->refresh()->excerpt)->toBe('تعديل إدارة الفعالية')
        ->and(EventInterest::query()->whereBelongsTo($event)->count())->toBe(1);
});

test('approved course details retain every existing FAQ byte and preserve operational state on repeated runs', function (): void {
    $event = Event::query()->where('slug', 'quran-memorization-2027')->firstOrFail();
    $anchor = '<h3>١. ولدي بدأ بالحفظ، ولكنه لم يكمل.</h3>';
    $original = file_get_contents(database_path('migrations/2026_12_28_172500_seed_quran_memorization_2027_event.php'));
    $before = str($original)->after($anchor)->before("\nHTML,")->prepend($anchor)->toString();
    $after = str($event->description_html)->after($anchor)->prepend($anchor)->toString();
    expect(trim($after))->toBe(trim($before))->and(substr_count($after, '<h3>'))->toBe(16);

    $event->update(['seat_capacity' => 121, 'requires_contract' => false, 'enrollment_status' => EventEnrollmentStatus::BookingOpen]);
    $approved = $event->description_html;
    $migration = require database_path('migrations/2026_12_29_210000_update_quran_course_description.php');
    $migration->up();
    $migration->down();
    $migration->up();

    expect($event->refresh()->description_html)->toBe($approved)
        ->and($event->seat_capacity)->toBe(121)
        ->and($event->enrollment_status)->toBe(EventEnrollmentStatus::BookingOpen);

    $event->update(['description_html' => '<p>Staff content.</p>']);
    expect(fn () => $migration->up())->toThrow(RuntimeException::class);
    expect($event->refresh()->description_html)->toBe('<p>Staff content.</p>');
});

test('public and UChat event discovery report and order by marketing priority without including draft events', function (): void {
    $early = Event::factory()->create(['priority' => 200, 'starts_at' => '2027-02-01 08:00:00', 'status' => EventStatus::Published]);
    $later = Event::factory()->create(['priority' => 200, 'starts_at' => '2027-02-02 08:00:00', 'status' => EventStatus::Published]);
    $ordinary = Event::factory()->create(['status' => EventStatus::Published, 'starts_at' => '2027-01-01 08:00:00']);
    $draft = Event::factory()->create(['priority' => 999, 'status' => EventStatus::Draft]);

    expect($ordinary->priority)->toBe(0);
    foreach (['/api/v1/events', '/api/v1/integrations/uchat/events'] as $url) {
        $this->getJson($url)
            ->assertOk()
            ->assertJsonPath('data.0.slug', $early->slug)
            ->assertJsonPath('data.0.priority', 200)
            ->assertJsonPath('data.1.slug', $later->slug)
            ->assertJsonPath('data.2.slug', 'quran-memorization-2027')
            ->assertJsonMissing(['slug' => $draft->slug]);
        $this->getJson($url.'/'.$ordinary->slug)
            ->assertOk()
            ->assertJsonPath('data.priority', 0);
    }
});
