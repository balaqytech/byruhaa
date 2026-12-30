<?php

namespace App\Modules\Events\Http\Requests;

use App\Http\Requests\Integrations\Uchat\UchatRequest;
use App\Modules\Identity\Services\PhoneNumberNormalizer;

class LookupAssistantEventInterestRequest extends UchatRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, array<int, mixed>> */
    public function rules(): array
    {
        return [
            'phone_number' => ['prohibited'],
            'email' => ['prohibited'],
            'event_slug' => ['required', 'string', 'max:255'],
            'student_id' => $this->isMethod('DELETE') ? ['sometimes', 'required', 'integer', 'min:1'] : ['prohibited'],
        ];
    }

    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();
        $this->merge([
            'phone_number' => blank($this->input('phone_number')) ? null : app(PhoneNumberNormalizer::class)->normalize($this->input('phone_number')),
            'email' => blank($this->input('email')) ? null : mb_strtolower(trim((string) $this->input('email'))),
        ]);
    }
}
