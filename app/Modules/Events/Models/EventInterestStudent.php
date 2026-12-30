<?php

namespace App\Modules\Events\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $event_interest_id
 * @property string $student_name
 * @property int $student_grade
 * @property array<string, mixed>|null $additional_data
 * @property string $identity_hash
 * @property Carbon|null $withdrawn_at
 */
#[Fillable(['student_name', 'student_grade', 'additional_data', 'identity_hash', 'withdrawn_at'])]
class EventInterestStudent extends Model
{
    /** @return BelongsTo<EventInterest, $this> */
    public function eventInterest(): BelongsTo
    {
        return $this->belongsTo(EventInterest::class);
    }

    protected function casts(): array
    {
        return ['student_grade' => 'integer', 'additional_data' => 'array', 'withdrawn_at' => 'datetime'];
    }

    /** @return array{id: int, student_name: string, student_grade: int, additional_data: object} */
    public function snapshot(): array
    {
        return [
            'id' => $this->id,
            'student_name' => $this->student_name,
            'student_grade' => $this->student_grade,
            'additional_data' => (object) ($this->additional_data ?? []),
        ];
    }
}
