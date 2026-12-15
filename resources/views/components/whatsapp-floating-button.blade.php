@props([
    'whatsappUrl' => 'https://wa.me/'.config('coffee.whatsapp_number').'?text='.rawurlencode('السلام عليكم، أود التحدث مع سلمة، مساعد فعاليات بيرحاء.'),
])

<a href="{{ $whatsappUrl }}" target="_blank" rel="noopener noreferrer" data-whatsapp-floating-button
    class="fixed bottom-24 end-4 z-[60] inline-flex max-w-[calc(100vw-2rem)] items-center gap-3 rounded-full bg-white py-1.5 ps-4 pe-1.5 text-[#123329] shadow-xl ring-1 ring-[#123329]/15 transition duration-300 hover:-translate-y-0.5 focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-[#009060] motion-reduce:transition-none lg:bottom-6 lg:end-6">
    <span class="grid text-start leading-tight">
        <strong class="text-sm">اسأل سلمة</strong>
        <span class="text-xs text-[#526c61]">يجيبك الآن في واتساب</span>
    </span>
    <img src="{{ asset('images/salama.jpg') }}" alt="" width="44" height="44" class="size-11 shrink-0 rounded-full object-contain">
</a>
