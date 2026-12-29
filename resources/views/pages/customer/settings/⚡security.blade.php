<?php

use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('إعدادات الأمان')] class extends Component {
    public string $current_password = '';
    public string $password = '';
    public string $password_confirmation = '';

    public function updatePassword(): void
    {
        $customer = Auth::guard('customer')->user();

        $validated = $this->validate([
            'current_password' => ['required', 'current_password:customer'],
            'password' => ['required', 'string', Password::defaults(), 'confirmed'],
        ]);

        $customer->forceFill([
            'password' => Hash::make($validated['password']),
        ])->save();

        $this->reset('current_password', 'password', 'password_confirmation');

        Flux::toast(variant: 'success', text: __('ui.messages.password_updated'));
    }
}; ?>

<section class="w-full">
    @include('partials.settings-heading')

    <flux:heading class="sr-only">{{ __('ui.security.settings') }}</flux:heading>

    <x-pages::customer.settings.layout :heading="__('ui.security.heading')" :subheading="__('ui.security.subheading')">
        @if (config('byruhaa.customer_magic_links.enabled'))
            <div class="my-6 space-y-3">
                <flux:heading>الدخول عبر واتساب</flux:heading>
                <flux:text>{{ auth('customer')->user()?->hasVerifiedPhone() ? 'رقم واتساب موثّق. يمكنك طلب رابط دخول دون كلمة مرور.' : 'رقم الهاتف غير موثّق بعد. اطلب رابطًا واضغط تأكيد المتابعة من هذا المتصفح لتوثيقه.' }}</flux:text>
                <flux:link :href="route('customer.magic-link.request')">طلب رابط واتساب</flux:link>
            </div>
        @endif
        @if (! auth('customer')->user()?->passwordless_only)
        <form wire:submit="updatePassword" class="my-6 w-full space-y-6">
            <flux:input wire:model="current_password" :label="__('ui.fields.current_password')" type="password" required autocomplete="current-password" viewable />
            <flux:input wire:model="password" :label="__('ui.fields.new_password')" type="password" required autocomplete="new-password" viewable />
            <flux:input wire:model="password_confirmation" :label="__('ui.fields.password_confirmation')" type="password" required autocomplete="new-password" viewable />

            <flux:button variant="primary" type="submit" data-test="update-password-button">
                {{ __('ui.actions.save_password') }}
            </flux:button>
        </form>
        @else
            <flux:text>تستخدم روابط واتساب لتأمين حسابك دون كلمة مرور.</flux:text>
        @endif
    </x-pages::customer.settings.layout>
</section>
