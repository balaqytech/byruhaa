<?php

namespace App\Modules\Events\Http\Requests;

use App\Http\Requests\Integrations\Uchat\UchatRequest;

class CheckoutEventAddonOrderRequest extends UchatRequest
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
            'cart_revision' => ['required', 'integer', 'min:0'],
            'quote_hash' => ['required', 'string', 'regex:/^[a-f0-9]{64}$/'],
            'amount_baisa' => ['prohibited'],
        ];
    }
}
