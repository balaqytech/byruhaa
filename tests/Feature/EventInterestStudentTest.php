<?php

use App\Enums\EventEnrollmentStatus;
use App\Enums\EventInterestStatus;
use App\Filament\Resources\Events\Pages\ViewEvent;
use App\Filament\Resources\Events\RelationManagers\EventInterestsRelationManager;
use App\Jobs\UchatWebhookJob;
use App\Modules\Events\Models\Booking;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventInterest;
use App\Modules\Events\Models\EventInterestStudent;
use App\Modules\Identity\Models\Customer;
use App\Modules\Identity\Models\FamilyMember;
use App\Modules\Identity\Models\User;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

beforeEach(function (): void {
    Queue::fake();
    config([
        'byruhaa.uchat.api_token' => 'legacy-api-test-token',
        'byruhaa.uchat.owner_key_secret' => 'legacy-api-test-owner-secret',
        'byruhaa.uchat.webhook_url' => 'https://partner.test/events',
        'byruhaa.uchat.webhook_signing_secret' => 'signing-test',
        'byruhaa.uchat.webhook_bearer_token' => 'test-webhook-bearer',
        'byruhaa.admin_integration.outbound_events_enabled' => true,
    ]);
    $this->withToken('legacy-api-test-token')->withHeader('X-WhatsApp-Phone', '91234567');
});

test('student interest is required for configured courses, supports siblings and stable correction', function () {
    Customer::factory()->create(['phone_number' => '+96891234567']);
    $event = Event::factory()->create(['enrollment_status' => EventEnrollmentStatus::InterestOpen, 'interest_requires_student' => true, 'interest_minimum_grade' => 7, 'interest_maximum_grade' => 12]);
    $url = '/api/v1/integrations/uchat/event-interests';
    $base = ['event_slug' => $event->slug, 'contact_consent' => true];
    $this->putJson($url, $base)->assertUnprocessable();
    $this->putJson($url, $base + ['student_name' => 'طالب تجريبي', 'student_grade' => 6])->assertUnprocessable();
    $this->putJson($url, $base + ['student_name' => 'طالب تجريبي', 'student_grade' => '٧'])
        ->assertCreated()->assertJsonPath('data.students.0.student_grade', 7)
        ->assertJsonPath('data.student_data_revision', 1);
    $firstId = EventInterestStudent::firstOrFail()->id;
    $this->putJson($url, $base + ['student_name' => 'طالب تجريبي', 'student_grade' => 7])
        ->assertOk()->assertJsonPath('data.student_data_revision', 1);
    $this->putJson($url, $base + ['student_name' => 'طالب آخر', 'student_grade' => 9])
        ->assertOk()->assertJsonCount(2, 'data.students')->assertJsonPath('data.student_data_revision', 2);
    $this->putJson($url, $base + ['student_id' => $firstId, 'student_name' => 'طالب مصحح', 'student_grade' => 8])
        ->assertOk()->assertJsonPath('data.students.0.id', $firstId)->assertJsonPath('data.students.0.student_grade', 8)
        ->assertJsonPath('data.student_data_revision', 3);

    $interest = EventInterest::query()->firstOrFail();
    expect(EventInterest::count())->toBe(1)
        ->and($interest->webhookDeliveries()->where('event', 'interest.created')->count())->toBe(1)
        ->and($interest->webhookDeliveries()->where('event', 'interest.updated')->count())->toBe(2)
        ->and(Booking::count())->toBe(0)->and(FamilyMember::count())->toBe(0);
    $created = $interest->webhookDeliveries()->where('event', 'interest.created')->firstOrFail()->dispatch_payload;
    $updated = $interest->webhookDeliveries()->where('event', 'interest.updated')->orderByDesc('id')->firstOrFail()->dispatch_payload;
    expect(data_get($created, 'data.interest.student_data_revision'))->toBe(1)
        ->and(data_get($updated, 'data.interest.student_data_revision'))->toBe(3)
        ->and(data_get($updated, 'data.interest.students.0.student_name'))->toBe('طالب مصحح')
        ->and(data_get($updated, 'domain'))->toBe('events');
    Queue::assertPushed(UchatWebhookJob::class, function ($job): bool {
        return data_get($job->payload, 'event') === 'interest.updated'
            && data_get($job->payload, 'data.interest.student_data_revision') === 3
            && is_object(data_get($job->payload, 'data.interest.students.0.additional_data'));
    });
    $this->getJson($url.'?event_slug='.$event->slug)->assertOk()->assertJsonCount(2, 'data.students');
    $this->deleteJson($url.'?event_slug='.$event->slug)->assertOk()->assertJsonPath('data.status', 'withdrawn')->assertJsonCount(0, 'data.students');
    $this->putJson($url, $base + ['student_name' => 'طالب مصحح', 'student_grade' => 8])
        ->assertOk()->assertJsonCount(1, 'data.students')->assertJsonPath('data.students.0.id', $firstId);
    expect($interest->allStudents()->count())->toBe(2);
});

test('student correction is scoped to the guardian and additional data is strictly configured', function () {
    $customer = Customer::factory()->create(['phone_number' => '+96891234567']);
    $other = Customer::factory()->create();
    $event = Event::factory()->create(['enrollment_status' => EventEnrollmentStatus::InterestOpen, 'interest_requires_student' => true, 'interest_extra_fields' => [
        ['key' => 'school_type', 'label' => 'نوع المدرسة', 'type' => 'select', 'required' => true, 'options' => ['private', 'public']],
    ]]);
    $otherInterest = EventInterest::factory()->for($other)->for($event)->create();
    $otherStudent = $otherInterest->students()->create(['student_name' => 'Other Student', 'student_grade' => 8, 'identity_hash' => hash('sha256', 'other')]);
    $base = ['event_slug' => $event->slug, 'contact_consent' => true, 'student_name' => 'طالب تجريبي', 'student_grade' => 8];
    $url = '/api/v1/integrations/uchat/event-interests';
    $this->putJson($url, $base)->assertUnprocessable();
    $this->putJson($url, $base + ['additional_data' => ['school_type' => 'private', 'passport' => 'test']])->assertUnprocessable();
    $this->putJson($url, $base + ['additional_data' => ['school_type' => 'unknown']])->assertUnprocessable();
    $this->putJson($url, $base + ['student_id' => $otherStudent->id, 'additional_data' => ['school_type' => 'private']])->assertUnprocessable();
    $this->putJson($url, $base + ['additional_data' => ['school_type' => 'private']])->assertCreated()
        ->assertJsonPath('data.students.0.additional_data.school_type', 'private');
    $this->putJson($url, $base)->assertOk()->assertJsonPath('data.student_data_revision', 1);
    expect($customer->id)->not->toBe($other->id);
});

test('customer website requires name grade and explicit consent for configured interests', function () {
    $customer = Customer::factory()->create();
    $event = Event::factory()->create(['enrollment_status' => EventEnrollmentStatus::InterestOpen, 'interest_requires_student' => true]);
    $this->actingAs($customer, 'customer');

    Livewire::test('pages::customer.events.show', ['event' => $event])
        ->assertSee('اسم الطالب')
        ->call('expressInterest')->assertHasErrors(['interestContactConsent'])
        ->set('interestStudentName', 'طالب تجريبي')
        ->set('interestStudentGrade', '8')
        ->set('interestContactConsent', true)
        ->call('expressInterest')->assertHasNoErrors();

    expect(EventInterestStudent::query()->firstOrFail()->student_grade)->toBe(8);
});

test('staff can see the students on the event interest relation table', function () {
    $event = Event::factory()->create(['enrollment_status' => EventEnrollmentStatus::InterestOpen]);
    $customer = Customer::factory()->create();
    $interest = EventInterest::factory()->for($customer)->for($event)->create();
    $interest->students()->create(['student_name' => 'طالب تجريبي', 'student_grade' => 7, 'identity_hash' => hash('sha256', 'one')]);
    $staff = User::factory()->create();
    $this->actingAs($staff, 'web');

    Livewire::test(EventInterestsRelationManager::class, [
        'ownerRecord' => $event,
        'pageClass' => ViewEvent::class,
    ])->assertCanSeeTableRecords([$interest])->assertSee('طالب تجريبي')->assertSee('الصف 7');
});

test('specific withdrawal removes only that child and does not restore withdrawn siblings', function () {
    Customer::factory()->create(['phone_number' => '+96891234567']);
    $event = Event::factory()->create(['enrollment_status' => EventEnrollmentStatus::InterestOpen, 'interest_requires_student' => true]);
    $url = '/api/v1/integrations/uchat/event-interests';
    $base = ['event_slug' => $event->slug, 'contact_consent' => true];
    $this->putJson($url, $base + ['student_name' => 'طالب أول', 'student_grade' => 7])->assertCreated();
    $firstId = EventInterestStudent::query()->firstOrFail()->id;
    $this->putJson($url, $base + ['student_name' => 'طالب ثان', 'student_grade' => 8])->assertOk();
    $interest = EventInterest::query()->firstOrFail();
    $secondId = $interest->students()->where('id', '!=', $firstId)->firstOrFail()->id;
    $other = EventInterest::factory()->for(Customer::factory())->for($event)->create();
    $otherStudent = $other->students()->create(['student_name' => 'Other Student', 'student_grade' => 8, 'identity_hash' => hash('sha256', 'other')]);

    $this->deleteJson($url, ['event_slug' => $event->slug, 'student_id' => $otherStudent->id])->assertNotFound();
    $this->deleteJson($url, ['event_slug' => $event->slug, 'student_id' => 0])->assertUnprocessable();
    $this->deleteJson($url, ['event_slug' => $event->slug, 'student_id' => $firstId])->assertOk()
        ->assertJsonPath('data.status', 'interested')->assertJsonCount(1, 'data.students')
        ->assertJsonPath('data.students.0.id', $secondId)->assertJsonPath('data.student_data_revision', 3);
    $this->deleteJson($url, ['event_slug' => $event->slug, 'student_id' => $firstId])->assertOk()
        ->assertJsonPath('data.student_data_revision', 3);
    $this->deleteJson($url, ['event_slug' => $event->slug, 'student_id' => $secondId])->assertOk()
        ->assertJsonPath('data.status', 'withdrawn')->assertJsonCount(0, 'data.students')
        ->assertJsonPath('data.student_data_revision', 4);
    $latest = $interest->webhookDeliveries()->where('event', 'interest.updated')->latest('id')->firstOrFail()->dispatch_payload;
    expect(data_get($latest, 'data.interest.students'))->toBe([])
        ->and(data_get($latest, 'data.interest.status'))->toBe('withdrawn')
        ->and($interest->allStudents()->count())->toBe(2);
    $this->putJson($url, $base + ['student_name' => 'طالب ثان', 'student_grade' => 8])->assertOk()
        ->assertJsonCount(1, 'data.students')->assertJsonPath('data.students.0.id', $secondId);
    $interest->refresh()->update(['status' => EventInterestStatus::BookingStarted]);
    $this->deleteJson($url, ['event_slug' => $event->slug])->assertUnprocessable();
    expect($interest->students()->count())->toBe(1);
});
