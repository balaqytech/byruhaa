<?php

namespace App\Modules\Events\Http\Requests;

use App\Http\Requests\Integrations\Uchat\UchatRequest;

class EventAddonRefundRequest extends UchatRequest
{
    protected function prepareForValidation(): void
    {
        parent::prepareForValidation();
        $this->merge(['idempotency_key' => $this->header('Idempotency-Key') ?? $this->input('idempotency_key')]);
    }

    public function rules(): array
    {
        return [
            ...parent::rules(),
            'idempotency_key' => ['required', 'string', 'max:100'],
            'line_ids' => ['required', 'array', 'min:1', 'max:100'],
            'line_ids.*' => ['required', 'integer', 'min:1', 'distinct'],
            'reason' => ['required', 'string', 'max:1000'],
            'amount_baisa' => ['prohibited'],
        ];
    }
}
