<?php

namespace App\Modules\Events\Http\Requests;

use App\Http\Requests\Integrations\Uchat\UchatRequest;

class UpsertEventAddonCartLineRequest extends UchatRequest
{
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'booking_family_member_id' => ['required', 'integer', 'min:1'],
            'addon_id' => ['required', 'integer', 'min:1'],
            'amount_baisa' => ['prohibited'],
            'quantity' => ['prohibited'],
        ];
    }
}
