<x-layouts::auth :title="__('ربط Claude بحساب الموظف')">
    <flux:heading size="xl">{{ __('ربط Claude بحساب الموظف') }}</flux:heading>
    <flux:text>{{ __('سيتمكن Claude من قراءة الفعاليات والحجوزات التي تسمح بها صلاحيات حسابك الحالي.') }}</flux:text>
    @if ($user->checkPermissionTo('Approve:Booking', 'web'))
        <flux:text>{{ __('يمكن لـ Claude الموافقة على الحجوزات باستخدام صلاحية حسابك.') }}</flux:text>
    @endif
    @if (config('staff-mcp.management_enabled'))
        <flux:text>تتوفر أيضًا أدوات تعديل الفعاليات والخصومات والحجوزات بحسب صلاحيات حسابك الحالية؛ يستطيع المساعد تنفيذ هذه العمليات بعد ربط الحساب.</flux:text>
    @endif
    @if (config('staff-mcp.store_enabled'))
        <flux:text>تتوفر أدوات قراءة منتجات وطلبات المتجر بحسب صلاحيات الحساب، وتتوفر أدوات الإدارة عند تفعيلها.</flux:text>
    @endif
    <flux:text>{{ __('الحساب') }} <bdi>{{ $user->email }}</bdi></flux:text>

    <div class="flex flex-wrap gap-3">
        <form method="POST" action="{{ route('staff-mcp.oauth.approve', absolute: false) }}">
            @csrf
            <input type="hidden" name="auth_token" value="{{ $authToken }}">
            <flux:button type="submit" variant="primary">{{ __('السماح بالربط') }}</flux:button>
        </form>

        <form method="POST" action="{{ route('staff-mcp.oauth.deny', absolute: false) }}">
            @csrf
            @method('DELETE')
            <input type="hidden" name="auth_token" value="{{ $authToken }}">
            <flux:button type="submit">{{ __('رفض') }}</flux:button>
        </form>
    </div>
</x-layouts::auth>
