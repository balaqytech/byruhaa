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
        ->and($event->schedule_text)->toContain('٦ يناير ٢٠٢٧')
        ->and($event->starts_at)->toBeNull()
        ->and($event->ends_at)->toBeNull()
        ->and($event->seat_capacity)->toBe(0)
        ->and($event->price_baisa)->toBe(4900)
        ->and($event->contract_terms_html)->toBeNull()
        ->and($event->booking_approval_mode)->toBeNull()
        ->and($event->discounts()->count())->toBe(0)
        ->and($event->priceTiers()->count())->toBe(0)
        ->and($event->paymentPlans()->count())->toBe(0)
        ->and($event->description_html)->toContain('من الصف السابع إلى الصف الثاني عشر', 'إبداء الاهتمام مجاني بلا التزام', 'رسوم الاشتراك في الدورة معتمدة: 4.900 ريال عُماني', 'اسم وليّ الأمر، ورقمه، واسم ابنه، وصفّه الدراسي', 'كتيب عملي (مطبوع وPDF)', 'أكمل يوم ابنك في بيرحاء (خيارات قيد الدراسة)', 'هل سيحفظ القرآن في هذه الدورة؟');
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
