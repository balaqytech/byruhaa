<?php

namespace App\Modules\Events\Actions;

use App\Enums\EventInterestSource;
use App\Enums\EventInterestStatus;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventInterest;
use App\Modules\Events\Models\EventInterestStudent;
use App\Modules\Identity\Models\Customer;
use App\Services\Webhooks\ByruhaaWebhookSender;
use App\Support\EventInterestFields;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ExpressEventInterest
{
    public function __construct(private ByruhaaWebhookSender $webhookSender) {}

    /** @param array<string, mixed> $data */
    public function execute(Customer $customer, Event $event, array $data, EventInterestSource $source): EventInterest
    {
        return DB::transaction(function () use ($customer, $event, $data, $source): EventInterest {
            $event = Event::query()->lockForUpdate()->findOrFail($event->id);
            if (! $event->isPublished() || ! $event->canExpressInterest()) {
                throw ValidationException::withMessages(['event' => 'هذه الفعالية لا تستقبل إبداء الاهتمام حاليًا.']);
            }

            $studentData = EventInterestFields::student($event, $data);
            if ($studentData !== null && ! in_array($data['contact_consent'] ?? false, [true, 1, '1', 'true', 'yes', 'on'], true)) {
                throw ValidationException::withMessages(['contact_consent' => 'يلزم الموافقة على التواصل عند تسجيل بيانات الطالب.']);
            }
            $interest = EventInterest::query()->firstOrNew(['customer_id' => $customer->id, 'event_id' => $event->id]);
            $created = ! $interest->exists;
            $reactivated = $interest->status === EventInterestStatus::Withdrawn;
            $interest->fill([
                'status' => $created || $reactivated ? EventInterestStatus::Interested : $interest->status,
                'source' => $source,
                'preferred_contact_channel' => $data['preferred_contact_channel'] ?? $interest->preferred_contact_channel,
                'source_reference' => $data['source_reference'] ?? $interest->source_reference,
                'contact_consent_at' => ($data['contact_consent'] ?? false) && ($reactivated || ! $interest->contact_consent_at) ? now() : $interest->contact_consent_at,
                'last_expressed_at' => now(),
                'withdrawn_at' => null,
            ])->save();

            $changed = false;
            if ($reactivated) {
                $interest->students()->update(['withdrawn_at' => now()]);
            }
            if ($studentData !== null) {
                $studentId = $studentData['student_id'];
                unset($studentData['student_id']);
                $match = $interest->allStudents()->where('identity_hash', $studentData['identity_hash'])->first();
                $student = $studentId === null ? $match : $interest->allStudents()->find($studentId);

                if ($studentId !== null && ($student === null || ($match !== null && $match->id !== $student->id))) {
                    throw ValidationException::withMessages(['student_id' => 'الطالب المحدد غير صالح لهذا الاهتمام أو أن بياناته مكررة.']);
                }

                $student ??= new EventInterestStudent;
                $studentData['additional_data'] = EventInterestFields::additionalData(
                    $event,
                    array_key_exists('additional_data', $data) ? $data['additional_data'] : ($student->withdrawn_at === null ? $student->additional_data : null)
                );
                $student->fill($studentData + ['withdrawn_at' => null]);
                $changed = ! $student->exists || $student->isDirty();
                if ($changed) {
                    $interest->allStudents()->save($student);
                }
            }

            if ($changed || $reactivated) {
                $interest->increment('student_data_revision');
            }
            $interest->load(['customer', 'event', 'students']);

            if ($created) {
                $this->webhookSender->sendInterestCreated($interest);
            } elseif ($changed || $reactivated) {
                $this->webhookSender->sendInterestUpdated($interest);
            }

            return $interest;
        });
    }
}
