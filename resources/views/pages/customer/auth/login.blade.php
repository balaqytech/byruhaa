@extends('layouts.public', ['title' => __('ui.actions.log_in')])

@section('content')
    <section class="mx-auto flex min-h-[calc(100svh-5rem)] w-full max-w-md items-center px-4 py-16 sm:px-6 lg:px-8">
        <div class="public-card w-full rounded-sm border border-[#2a8069]/12 bg-white/78 p-6 shadow-xl shadow-[#123329]/8 dark:border-white/10 dark:bg-white/8 dark:shadow-black/20">
            <div class="flex flex-col gap-6">
        <x-auth-header :title="__('ui.auth.login_title')" :description="__('ui.auth.login_description')" />

        @if (config('byruhaa.customer_magic_links.enabled'))
            <a href="{{ route('customer.magic-link.request') }}" class="block rounded-md bg-emerald-700 px-4 py-3 text-center font-semibold text-white">الدخول وإنشاء الحساب عبر واتساب دون كلمة مرور</a>
            <p class="text-center text-sm text-zinc-600 dark:text-zinc-400">أو استخدم الطريقة التقليدية أدناه.</p>
        @endif

        <!-- Session Status -->
        <x-auth-session-status class="text-center" :status="session('status')" />


        <form method="POST" action="{{ route('login.store') }}" class="flex flex-col gap-6">
            @csrf

            <flux:input
                name="login"
                :label="__('ui.auth.email_or_phone')"
                :value="old('login')"
                type="text"
                required
                autofocus
                autocomplete="username"
                placeholder="email@example.com or 9XXXXXXX"
            />

            <!-- Password -->
            <div class="relative">
                <flux:input
                    name="password"
                    :label="__('ui.fields.password')"
                    type="password"
                    required
                    autocomplete="current-password"
                    :placeholder="__('ui.fields.password')"
                    viewable
                />

                @if (Route::has('password.request'))
                    <flux:link class="absolute top-0 text-sm end-0" :href="route('password.request')" wire:navigate>
                        {{ __('ui.auth.forgot_your_password') }}
                    </flux:link>
                @endif
            </div>

            <!-- Remember Me -->
            <flux:checkbox name="remember" :label="__('ui.auth.remember_me')" :checked="old('remember')" />

            <div class="flex items-center justify-end">
                <flux:button variant="primary" type="submit" class="w-full" data-test="login-button">
                    {{ __('ui.actions.log_in') }}
                </flux:button>
            </div>
        </form>

        <div class="space-x-1 text-sm text-center rtl:space-x-reverse text-zinc-600 dark:text-zinc-400">
            <span>{{ __('ui.auth.dont_have_account') }}</span>
            <flux:link :href="route('register')" wire:navigate>{{ __('ui.actions.sign_up') }}</flux:link>
        </div>
        @if (config('byruhaa.minor_accounts.enabled', true))
            <div class="text-center text-sm text-zinc-600 dark:text-zinc-400">
                <a href="{{ route('minor.login') }}" class="font-semibold text-emerald-700 underline dark:text-emerald-300">دخول حساب القائد</a>
                <p class="mt-2">للدخول برمز العضوية وكلمة المرور بعد تفعيل الحساب.</p>
            </div>
        @endif
            </div>
        </div>
    </section>
@endsection
