<?php

namespace App\Modules\Identity\Http\Requests;

use App\Http\Requests\Integrations\Uchat\UchatRequest;

class UchatMagicLinkRequest extends UchatRequest
{
    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'name' => ['nullable', 'string', 'max:255'],
            'minor_profile_id' => ['prohibited'],
            'password' => ['prohibited'],
            'password_confirmation' => ['prohibited'],
            'civil_id' => ['prohibited'],
            'email' => ['prohibited'],
            'redirect' => ['prohibited'],
            'url' => ['prohibited'],
        ];
    }
}
