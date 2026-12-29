<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Modules\Identity\Models\Customer;
use App\Modules\Identity\Services\CustomerMagicLinks;
use App\Modules\Identity\Services\PhoneNumberNormalizer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class CustomerMagicLinkController
{
    public function showRequest(): Response
    {
        abort_unless(config('byruhaa.customer_magic_links.enabled'), 404);

        return response()->view('pages.customer.auth.magic-link-request')->header('Cache-Control', 'private, no-store');
    }

    public function requestLink(Request $request, CustomerMagicLinks $links, PhoneNumberNormalizer $phones): RedirectResponse
    {
        abort_unless(config('byruhaa.customer_magic_links.enabled'), 404);
        $input = $request->input('phone_number');
        $phone = $phones->normalize(is_string($input) ? $input : null);
        validator(['phone_number' => $phone], ['phone_number' => ['required', 'string', 'phone:INTERNATIONAL,OM']])->validate();
        $customer = $request->user('customer');
        if ($customer instanceof Customer && $customer->phone_number !== $phone) {
            return back()->withErrors(['phone_number' => 'يرجى استخدام رقم هاتف حسابك الحالي.']);
        }

        $result = $links->issue((string) $phone, null, $request->ip() ?? 'unknown');
        abort_if($result === 'rate_limited', 429, 'يرجى الانتظار قليلًا قبل طلب رابط جديد.');
        if ($result !== 'accepted') {
            return back()->withErrors(['phone_number' => 'تعذر إرسال رابط التحقق الآن. حاول لاحقًا.']);
        }

        return redirect()->route('customer.magic-link.request')->with('status', 'إن أمكن إيصال الرابط فسيصلك عبر واتساب. افتح الرابط وأكّد المتابعة لاستخدامه خلال عشر دقائق.');
    }

    public function showConfirm(): Response
    {
        abort_unless(config('byruhaa.customer_magic_links.enabled'), 404);

        return $this->confirmationPage();
    }

    public function confirm(Request $request, CustomerMagicLinks $links): Response|RedirectResponse
    {
        abort_unless(config('byruhaa.customer_magic_links.enabled'), 404);
        // Do not call validate() for credentials: web validation redirects can flash old input.
        $credential = $request->input('credential');
        if (! is_string($credential) || ! preg_match('/\A[a-f0-9]{64}\z/D', $credential)) {
            return $this->confirmationPage('invalid', status: 422);
        }

        $rawName = $request->input('name');
        $name = is_string($rawName) ? trim($rawName) : null;
        $registration = Validator::make(
            ['name' => $name, 'consent_accepted' => $request->input('consent_accepted')],
            ['name' => ['required', 'string', 'max:255'], 'consent_accepted' => ['required', 'accepted']],
            ['name.required' => 'اكتب اسم ولي الأمر.', 'consent_accepted.accepted' => 'يجب الموافقة على الشروط وسياسة الخصوصية.', 'consent_accepted.required' => 'يجب الموافقة على الشروط وسياسة الخصوصية.'],
        );
        $validRegistration = $request->boolean('register') && $registration->passes();
        $session = $request->user('customer');

        $result = $links->redeem(
            $credential,
            $session instanceof Customer ? $session : null,
            $validRegistration ? $name : null,
            $validRegistration,
        );

        if ($result['state'] === 'registration_required') {
            return $this->confirmationPage(
                'registration_required',
                credential: $credential,
                name: $name ?? $result['suggested_name'] ?? '',
                registrationErrors: $request->boolean('register') ? array_values($registration->errors()->all()) : [],
            );
        }

        if ($result['state'] !== 'authenticated' || ! ($result['customer'] ?? null) instanceof Customer) {
            return $this->confirmationPage($result['state'], status: 422);
        }

        Auth::guard('minor-profile')->logout();
        $request->session()->forget(['store_cart_token', 'store_checkout_idempotency_keys', 'store_checkout_idempotency_key', 'url.intended']);
        Auth::guard('customer')->login($result['customer']);
        $request->session()->regenerate();

        return redirect()->route('customer.dashboard')->with('magic_link_authenticated', true)->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }

    /** @param list<string> $registrationErrors */
    private function confirmationPage(string $state = 'confirm', #[\SensitiveParameter] ?string $credential = null, string $name = '', array $registrationErrors = [], int $status = 200): Response
    {
        $nonce = Str::random(32);

        return response()->view('pages.customer.auth.magic-link-confirm', compact('state', 'credential', 'name', 'registrationErrors', 'nonce'), $status)
            ->header('Cache-Control', 'private, no-store, max-age=0')
            ->header('Referrer-Policy', 'no-referrer')
            ->header('X-Robots-Tag', 'noindex, nofollow')
            ->header('Content-Security-Policy', "default-src 'none'; script-src 'nonce-{$nonce}'; style-src 'unsafe-inline'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
    }
}
