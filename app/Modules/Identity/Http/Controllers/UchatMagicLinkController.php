<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Identity\Http\Requests\UchatMagicLinkRequest;
use App\Modules\Identity\Services\CustomerMagicLinks;
use Illuminate\Http\JsonResponse;

class UchatMagicLinkController
{
    public function store(UchatMagicLinkRequest $request, CustomerMagicLinks $links): JsonResponse
    {
        // UChat may ask delivery to the conversation phone, never obtain the raw link,
        // verify the phone, create an account or establish a browser session by itself.
        $name = $request->validated('name');
        $result = $links->issue($request->phone(), is_string($name) && trim($name) !== '' ? trim($name) : null, $request->ip() ?? 'unknown', integration: true);
        if ($result === 'rate_limited') {
            return response()->json(['code' => 'rate_limited', 'message' => 'يرجى الانتظار قبل طلب رابط جديد.'], 429);
        }
        if ($result !== 'accepted') {
            return response()->json(['code' => 'magic_link_unavailable', 'message' => 'تعذر إرسال رابط التحقق الآن. حاول لاحقًا.'], 503);
        }

        return response()->json(['data' => ['status' => 'accepted']], 202)->header('Cache-Control', 'no-store');
    }
}
