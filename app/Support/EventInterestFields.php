<?php

namespace App\Support;

use App\Modules\Events\Models\Event;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class EventInterestFields
{
    /** @return array<string, string> */
    public static function typeOptions(): array
    {
        return [
            'text' => 'نص قصير',
            'select' => 'قائمة اختيارات',
            'number' => 'رقم',
            'checkbox' => 'نعم / لا',
        ];
    }

    public static function isSafeKey(string $key): bool
    {
        return preg_match('/\A[a-z][a-z0-9_]{0,39}\z/', $key) === 1
            && preg_match('/(?:password|secret|token|otp|passport|civil|identity|national_id|phone|email|medical|health|birth|student_name|student_grade|student_id)/i', $key) !== 1;
    }

    /**
     * @return array<int, array{key: string, label: string, type: string, required: bool, options: array<int, string>}>
     */
    public static function definitions(mixed $fields): array
    {
        $definitions = [];

        foreach (ParticipantExtraFields::normalizeFields($fields) as $field) {
            if (count($definitions) >= 10 || ! self::isSafeKey($field['key']) || isset($definitions[$field['key']])
                || ! array_key_exists($field['type'], self::typeOptions())) {
                continue;
            }

            $definitions[$field['key']] = [
                'key' => $field['key'],
                'label' => $field['label'],
                'type' => $field['type'],
                'required' => $field['required'],
                'options' => $field['options'],
            ];
        }

        return array_values($definitions);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{student_id: int|null, student_name: string, student_grade: int, identity_hash: string}|null
     */
    public static function student(Event $event, array $data): ?array
    {
        $hasStudent = $event->interest_requires_student || filled($data['student_name'] ?? null)
            || filled($data['student_grade'] ?? null) || filled($data['student_id'] ?? null)
            || array_key_exists('additional_data', $data) && $data['additional_data'] !== null;

        if (! $hasStudent) {
            return null;
        }

        $name = $data['student_name'] ?? null;
        if (is_string($name)) {
            $name = trim(preg_replace('/\s+/u', ' ', $name) ?? $name);
        }
        $grade = $data['student_grade'] ?? null;
        if (is_string($grade)) {
            $grade = strtr(trim($grade), ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9', '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9']);
        }

        $minimum = $event->interest_minimum_grade ?? 1;
        $maximum = $event->interest_maximum_grade ?? 12;
        $validated = Validator::make([
            'student_name' => $name,
            'student_grade' => $grade,
            'student_id' => $data['student_id'] ?? null,
        ], [
            'student_name' => ['required', 'string', 'min:2', 'max:255', "regex:/\A[\p{L}\p{M}][\p{L}\p{M}\s\-'’]*\z/u"],
            'student_grade' => ['required', 'integer', 'between:'.$minimum.','.$maximum],
            'student_id' => ['nullable', 'integer', 'min:1'],
        ], [
            'student_name.required' => 'اسم الطالب مطلوب.',
            'student_name.regex' => 'اكتب اسم الطالب دون أرقام أو رموز.',
            'student_grade.required' => 'الصف الدراسي مطلوب.',
            'student_grade.between' => "الصف الدراسي يجب أن يكون بين {$minimum} و{$maximum}.",
        ])->validate();

        $studentName = (string) $validated['student_name'];
        $studentGrade = (int) $validated['student_grade'];
        $identityName = mb_strtolower(preg_replace('/\p{M}/u', '', $studentName) ?? $studentName);

        return [
            'student_id' => isset($validated['student_id']) ? (int) $validated['student_id'] : null,
            'student_name' => $studentName,
            'student_grade' => $studentGrade,
            'identity_hash' => hash('sha256', $identityName."\0".$studentGrade),
        ];
    }

    /** @return array<string, mixed> */
    public static function additionalData(Event $event, mixed $data): array
    {
        $fields = self::definitions($event->interest_extra_fields);
        $keys = array_column($fields, 'key');
        $data ??= [];

        if (! is_array($data) || array_diff(array_keys($data), $keys) !== []) {
            throw ValidationException::withMessages(['additional_data' => 'تُقبل فقط الحقول الإضافية المعتمدة لهذه الفعالية.']);
        }

        $rules = ['additional_data' => ['present', 'array', 'max:10']];
        foreach ($fields as $field) {
            $presence = $field['required'] ? 'required' : 'nullable';
            $rules['additional_data.'.$field['key']] = match ($field['type']) {
                'select' => [$presence, 'string', 'max:255', Rule::in($field['options'])],
                'number' => [$presence, 'numeric', 'between:-1000000,1000000'],
                'checkbox' => [$presence, 'boolean'],
                default => [$presence, 'string', 'max:255'],
            };
        }

        Validator::make(['additional_data' => $data], $rules)->validate();

        // Stable ordering and types make identical requests true no-ops.
        $normalized = [];
        foreach ($fields as $field) {
            $key = $field['key'];
            if (! array_key_exists($key, $data) || $data[$key] === null || $data[$key] === '') {
                continue;
            }
            $normalized[$key] = match ($field['type']) {
                'checkbox' => (bool) $data[$key],
                'number' => 0 + $data[$key],
                default => trim((string) $data[$key]),
            };
        }
        ksort($normalized);

        return $normalized;
    }
}
