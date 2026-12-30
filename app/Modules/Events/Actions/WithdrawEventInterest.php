<?php

namespace App\Modules\Events\Actions;

use App\Enums\EventInterestStatus;
use App\Modules\Events\Models\Event;
use App\Modules\Events\Models\EventInterest;
use App\Services\Webhooks\ByruhaaWebhookSender;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class WithdrawEventInterest
{
    public function __construct(private ByruhaaWebhookSender $webhookSender) {}

    public function execute(EventInterest $interest, ?int $studentId = null): EventInterest
    {
        return DB::transaction(function () use ($interest, $studentId): EventInterest {
            Event::query()->lockForUpdate()->findOrFail($interest->event_id);
            $interest = EventInterest::query()->lockForUpdate()->findOrFail($interest->id);
            $student = $studentId === null ? null : $interest->allStudents()->findOrFail($studentId);

            if ($interest->status === EventInterestStatus::Withdrawn || ($student !== null && $student->withdrawn_at !== null)) {
                return $interest->load(['customer', 'event', 'students']);
            }

            if ($interest->status !== EventInterestStatus::Interested) {
                throw ValidationException::withMessages(['event' => 'لا يمكن إلغاء الاهتمام المرتبط بحجز قائم.']);
            }

            if ($student !== null) {
                $student->update(['withdrawn_at' => now()]);
            } else {
                $interest->students()->update(['withdrawn_at' => now()]);
            }

            if ($studentId === null || ! $interest->students()->exists()) {
                $interest->update(['status' => EventInterestStatus::Withdrawn, 'withdrawn_at' => now()]);
            }

            $interest->increment('student_data_revision');
            $interest->load(['customer', 'event', 'students']);
            $this->webhookSender->sendInterestUpdated($interest);

            return $interest;
        });
    }
}
