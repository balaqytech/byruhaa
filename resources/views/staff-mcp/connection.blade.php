<x-layouts::auth :title="__('ربط Claude')">
    <flux:heading size="xl">{{ __('ربط Claude') }}</flux:heading>
    @if ($connected)
        <flux:text>{{ __('يستطيع Claude قراءة الفعاليات والحجوزات ضمن صلاحياتك الحالية.') }}</flux:text>
        <form method="POST" action="{{ route('staff-mcp.disconnect', absolute: false) }}">
            @csrf
            @method('DELETE')
            <flux:button type="submit" variant="danger">{{ __('إلغاء الربط') }}</flux:button>
        </form>
    @else
        <flux:text>{{ __('لا يوجد ربط نشط مع Claude.') }}</flux:text>
    @endif

    <flux:link href="{{ route('filament.admin.pages.dashboard') }}">{{ __('العودة إلى لوحة الإدارة') }}</flux:link>
</x-layouts::auth>
