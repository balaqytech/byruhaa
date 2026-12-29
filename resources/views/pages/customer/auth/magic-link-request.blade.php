@extends('layouts.public', ['title' => 'الدخول عبر واتساب'])

@section('content')
    <section class="mx-auto flex min-h-[calc(100svh-5rem)] w-full max-w-md items-center px-4 py-16 sm:px-6 lg:px-8">
        <div class="public-card w-full rounded-sm border border-[#2a8069]/12 bg-white/78 p-6 shadow-xl shadow-[#123329]/8 dark:border-white/10 dark:bg-white/8 dark:shadow-black/20">
            <div class="flex flex-col gap-6">
                <x-auth-header title="الدخول عبر واتساب" description="أدخل رقم واتساب، وسنرسل إليك رابطًا صالحًا لمرة واحدة. لا تحتاج إلى كلمة مرور للحساب الجديد أو الحساب الذي تم التحقق من رقم هاتفه." />
                <x-auth-session-status class="text-center" :status="session('status')" />
                <form method="POST" action="{{ route('customer.magic-link.send') }}" class="flex flex-col gap-6">
                    @csrf
                    <flux:input name="phone_number" label="رقم واتساب" type="tel" required autofocus autocomplete="tel" placeholder="9XXXXXXX" :value="old('phone_number', auth('customer')->user()?->phone_number)" />
                    <flux:button variant="primary" type="submit" class="w-full">أرسل رابط الدخول عبر واتساب</flux:button>
                </form>
                <p class="text-sm text-zinc-600 dark:text-zinc-400">صاحب الحساب القديم الذي لم يتحقق من رقم هاتفه يدخل بكلمة المرور لأول مرة، ثم يطلب رابطًا لتوثيق الرقم.</p>
                <a class="text-sm font-semibold text-emerald-700 underline dark:text-emerald-300" href="{{ route('login') }}">الدخول التقليدي بكلمة المرور</a>
            </div>
        </div>
    </section>
@endsection
