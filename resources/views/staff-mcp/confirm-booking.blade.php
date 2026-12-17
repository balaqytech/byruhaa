<x-layouts::auth :title="__('تأكيد الموافقة على الحجز')">
    <flux:heading size="xl">{{ __('تأكيد الموافقة على الحجز') }}</flux:heading>

    <dl class="space-y-3">
        <div>
            <dt>{{ __('مرجع الحجز') }}</dt>
            <dd><bdi>{{ $booking['reference'] }}</bdi></dd>
        </div>
        <div>
            <dt>{{ __('الفعالية') }}</dt>
            <dd>{{ $booking['event'] }}</dd>
        </div>
        @if ($booking['starts_at'] !== null)
            <div>
                <dt>{{ __('الموعد') }}</dt>
                <dd>{{ $booking['starts_at']->format('Y-m-d H:i T') }}</dd>
            </div>
        @endif
        <div>
            <dt>{{ __('عدد المشاركين') }}</dt>
            <dd>{{ $booking['participant_count'] }}</dd>
        </div>
    </dl>

    @if ($booking['approved'])
        <flux:text>{{ __('تمت الموافقة على الحجز.') }}</flux:text>
    @elseif ($booking['confirmed'])
        <flux:text>{{ __('تم التأكيد. عد إلى Claude لإتمام الموافقة على هذا الحجز.') }}</flux:text>
    @else
        <flux:text>{{ __('يسمح التأكيد لـ Claude بالموافقة على هذا الحجز وإصدار عقود المشاركين.') }}</flux:text>
        <form method="POST" action="{{ route('staff-mcp.booking-approval.store', ['confirmation' => $confirmation], absolute: false) }}">
            @csrf
            <flux:button type="submit" variant="primary">{{ __('تأكيد الموافقة لهذا الحجز') }}</flux:button>
        </form>
    @endif
</x-layouts::auth>
