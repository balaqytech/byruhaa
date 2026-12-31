<?php

use App\Modules\Events\Models\EventAddonOrder;
use App\Modules\Events\Services\EventAddonCheckout;
use App\Modules\Events\Services\EventAddonPayments;
use App\Modules\Events\Services\EventAddonRefunds;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('أضف إلى مقعدك')] class extends Component
{
    #[Locked]
    public string $reference;

    #[Locked]
    public string $operationKey;

    #[Locked]
    public string $refundOperationKey;

    public array $refundLines = [];
    public array $refundReasons = [];

    public function mount(string $reference, EventAddonCheckout $checkout): void
    {
        $checkout->booking((int) Auth::guard('customer')->id(), $reference);
        $this->reference = $reference;
        $this->refundOperationKey = (string) Str::uuid();
        $this->operationKey = (string) Str::uuid();
    }

    public function selectAddon(int $participantId, int $addonId, EventAddonCheckout $checkout): void
    {
        $booking = $checkout->booking((int) Auth::guard('customer')->id(), $this->reference);
        $checkout->add($booking, $participantId, $addonId);
        $this->operationKey = (string) Str::uuid();
    }

    public function removeAddon(int $lineId, EventAddonCheckout $checkout): void
    {
        $booking = $checkout->booking((int) Auth::guard('customer')->id(), $this->reference);
        $checkout->remove($booking, $lineId);
        $this->operationKey = (string) Str::uuid();
    }

    public function submitOrder(int $revision, string $hash, EventAddonCheckout $checkout, EventAddonPayments $payments)
    {
        $booking = $checkout->booking((int) Auth::guard('customer')->id(), $this->reference);
        $order = $checkout->reserve($booking, $this->operationKey, $revision, $hash);
        $payment = $payments->initiate($order);
        if (filled($payment->checkoutUrl)) {
            return redirect()->away($payment->checkoutUrl);
        }
        return redirect()->route('customer.bookings.addons', ['reference' => $this->reference]);
    }

    public function resumePayment(string $orderReference, EventAddonCheckout $checkout, EventAddonPayments $payments)
    {
        $booking = $checkout->booking((int) Auth::guard('customer')->id(), $this->reference);
        $order = EventAddonOrder::query()->where('booking_id', $booking->id)->where('reference', $orderReference)->firstOrFail();
        $payment = $payments->initiate($order);
        if (filled($payment->checkoutUrl)) {
            return redirect()->away($payment->checkoutUrl);
        }
        return redirect()->route('customer.bookings.addons', ['reference' => $this->reference]);
    }

    public function requestRefund(string $orderReference, EventAddonCheckout $checkout, EventAddonRefunds $refunds): void
    {
        $booking = $checkout->booking((int) Auth::guard('customer')->id(), $this->reference);
        $order = EventAddonOrder::query()->where('booking_id', $booking->id)->where('reference', $orderReference)->firstOrFail();
        $key = (string) $order->id;
        $this->validate([
            'refundLines.'.$key => 'required|array|min:1|max:100',
            'refundLines.'.$key.'.*' => 'integer|min:1|distinct',
            'refundReasons.'.$key => 'required|string|max:1000',
        ]);
        $refunds->request($order, array_map('intval', $this->refundLines[$key]), $this->refundReasons[$key], $this->refundOperationKey);
        unset($this->refundLines[$key], $this->refundReasons[$key]);
        $this->refundOperationKey = (string) Str::uuid();
        session()->flash('addon-refund-submitted', true);
    }

    public function with(): array
    {
        $checkout = app(EventAddonCheckout::class);
        $booking = $checkout->booking((int) Auth::guard('customer')->id(), $this->reference);
        return [
            'catalog' => $checkout->catalog($booking),
            'cart' => $checkout->cart($booking),
            'orders' => EventAddonOrder::query()->where('booking_id', $booking->id)->with(['lines.participant.familyMember', 'refundRequests.lines'])->latest()->get(),
            'booking' => $booking,
        ];
    }
}; ?>

<section class="space-y-6">
    <header class="rounded-2xl bg-emerald-900 p-6 text-white md:p-8">
        <p class="text-sm text-emerald-100">الحجز رقم {{ $reference }}</p>
        <h1 class="mt-2 text-3xl font-semibold">أضف إلى مقعدك</h1>
        <p class="mt-2 text-emerald-100">اختر الإضافات المناسبة لكل مشارك. رسوم الحجز السابق تبقى كما هي.</p>
    </header>
    @if (session('addon-refund-submitted'))
        <p role="status" class="rounded-xl bg-emerald-50 p-4 text-emerald-900">{{ __('event_addons.refund_submitted') }}</p>
    @endif
    @if ($errors->any())
        <div role="alert" class="rounded-xl border border-red-200 bg-red-50 p-4 text-red-800">
            <p>تعذر إكمال العملية. راجع الاختيارات وحالة الحجز ثم حاول مرة أخرى.</p>
            @foreach ($errors->all() as $error)<p class="mt-1 text-sm">{{ __('event_addons.errors.'.$error) }}</p>@endforeach
        </div>
    @endif
    @unless ($catalog['eligible'])
        <div class="rounded-xl bg-amber-50 p-4 text-amber-900">{{ __('event_addons.errors.'.$catalog['denial_reason']) }}</div>
    @endunless
    <div class="grid gap-6 lg:grid-cols-3">
        <div class="space-y-5 lg:col-span-2">
            @foreach ($catalog['participants'] as $participant)
                <article class="rounded-2xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900" wire:key="participant-{{ $participant['booking_family_member_id'] }}">
                    <h2 class="text-lg font-semibold">{{ $participant['name'] }}</h2>
                    <div class="mt-4 grid gap-3 sm:grid-cols-2">
                        @foreach ($participant['addons'] as $addon)
                            <div class="flex flex-col gap-2 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700" wire:key="addon-{{ $participant['booking_family_member_id'] }}-{{ $addon['id'] }}">
                                <h3 class="font-semibold">{{ $addon['name'] }}</h3>
                                <p class="text-sm text-zinc-500">{{ $addon['description'] }}</p>
                                <p class="font-semibold text-emerald-700">{{ number_format($addon['amount_baisa'] / 1000, 3) }} OMR</p>
                                @if ($addon['remaining_capacity'] !== null)
                                    <p class="text-xs text-zinc-500">المتبقي: {{ $addon['remaining_capacity'] }}</p>
                                @endif
                                <button type="button" class="mt-auto rounded-lg bg-emerald-800 px-4 py-2 text-white disabled:opacity-40" wire:click="selectAddon({{ $participant['booking_family_member_id'] }}, {{ $addon['id'] }})" @disabled(! $addon['available'])>
                                    {{ $addon['available'] ? 'أضف للسلة' : 'غير متاح' }}
                                </button>
                            </div>
                        @endforeach
                    </div>
                    @foreach ($participant['selections'] as $selected)
                        <p class="mt-2 text-sm text-zinc-500">{{ $selected['name'] }} · {{ __('event_addons.statuses.'.$selected['status']) }} · {{ $selected['order_reference'] }}</p>
                    @endforeach
                </article>
            @endforeach
        </div>
        <aside class="h-fit rounded-2xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900">
            <h2 class="text-lg font-semibold">سلة الإضافات</h2>
            @forelse ($cart['lines'] as $line)
                <div class="mt-3 flex items-center justify-between gap-2 border-b border-zinc-100 pb-3 dark:border-zinc-700" wire:key="cart-line-{{ $line['id'] }}">
                    <div>
                        <p>{{ $line['name'] }}</p>
                        <p class="text-sm text-zinc-500">{{ collect($catalog['participants'])->firstWhere('booking_family_member_id', $line['booking_family_member_id'])['name'] ?? '-' }} · {{ number_format($line['amount_baisa'] / 1000, 3) }} OMR</p>
                    </div>
                    <button type="button" wire:click="removeAddon({{ $line['id'] }})" class="text-sm text-red-600">إزالة</button>
                </div>
            @empty
                <p class="mt-4 text-sm text-zinc-500">لم تختر إضافات بعد.</p>
            @endforelse
            @foreach ($cart['errors'] as $issue)
                <p class="mt-2 text-xs text-red-700">{{ __('event_addons.errors.'.$issue['code']) }}</p>
            @endforeach
            <p class="mt-5 flex justify-between font-semibold"><span>الإجمالي</span><span>{{ number_format($cart['total_baisa'] / 1000, 3) }} OMR</span></p>
            <button type="button" wire:click="submitOrder({{ $cart['revision'] }}, '{{ $cart['quote_hash'] }}')" wire:loading.attr="disabled" @disabled(! $cart['valid']) class="mt-4 w-full rounded-xl bg-emerald-800 px-4 py-3 font-semibold text-white disabled:opacity-40">تأكيد الإضافات والدفع</button>
        </aside>
    </div>
    @if ($orders->isNotEmpty())
        <article class="rounded-2xl border border-zinc-200 p-5 dark:border-zinc-700">
            <h2 class="text-lg font-semibold">طلبات الإضافات السابقة</h2>
            @foreach ($orders as $order)
                <div wire:key="order-{{ $order->id }}" class="mt-3 flex flex-wrap items-center justify-between gap-2 border-t border-zinc-100 pt-3">
                    <p>{{ $order->reference }} · {{ __('event_addons.statuses.'.$order->status) }} · {{ number_format($order->total_baisa / 1000, 3) }} OMR</p>
                    @if ($order->status === 'paid')
                        @php
                            $requestedIds = $order->refundRequests->where('status', '!=', 'rejected')->flatMap(fn ($refund) => $refund->lines->pluck('event_addon_order_line_id'))->all();
                            $refundableLines = $order->lines->where('status', 'paid')->whereNotIn('id', $requestedIds);
                        @endphp
                        @if ($refundableLines->isNotEmpty())
                            <details class="w-full rounded-xl border border-zinc-200 p-3 dark:border-zinc-700">
                                <summary class="cursor-pointer text-sm font-semibold">{{ __('event_addons.request_refund') }}</summary>
                                <form class="mt-3 space-y-3" wire:submit="requestRefund('{{ $order->reference }}')">
                                    @foreach ($refundableLines as $line)
                                        <label class="flex items-center gap-2 text-sm" wire:key="refund-line-{{ $line->id }}">
                                            <input type="checkbox" wire:model="refundLines.{{ $order->id }}" value="{{ $line->id }}">
                                            {{ $line->addon_name_snapshot }} · {{ $line->participant?->familyMember?->name }} · {{ number_format($line->unit_price_baisa / 1000, 3) }} OMR
                                        </label>
                                    @endforeach
                                    <label class="block text-sm">
                                        {{ __('event_addons.refund_reason') }}
                                        <textarea class="mt-1 w-full rounded-lg border border-zinc-300 bg-transparent p-2" wire:model="refundReasons.{{ $order->id }}" required maxlength="1000"></textarea>
                                    </label>
                                    <button type="submit" wire:loading.attr="disabled" class="rounded-lg border border-emerald-800 px-3 py-2 text-sm font-semibold">{{ __('event_addons.request_refund') }}</button>
                                </form>
                            </details>
                        @endif
                    @endif
                    @foreach ($order->refundRequests as $refund)
                        <p class="w-full text-sm text-zinc-500">{{ __('event_addons.request_refund') }} {{ $refund->reference }} · {{ __('event_addons.statuses.'.$refund->status) }}</p>
                    @endforeach
                    @if ($order->status === 'pending_payment' && $order->expires_at->isFuture())
                        <button type="button" class="rounded-lg bg-emerald-800 px-3 py-2 text-white" wire:click="resumePayment('{{ $order->reference }}')">استكمال الدفع</button>
                    @endif
                </div>
            @endforeach
        </article>
    @endif
</section>
