@extends('layouts.public', ['title' => $title, 'metaDescription' => $metaDescription])

@php
    $destinations = [
        ['key' => 'rabbaniyeen', 'title' => 'ربانيين', 'label' => 'برنامج حفظ القرآن للفتيان', 'copy' => 'حقّق حلمك: ابنك يحفظ كتاب الله، فيسكن النور صدره ويستقيم خُلُقه.', 'photo' => 'images/umrah-siyada-1448/quran.jpg', 'url' => $rabbaniyeen ? route('events.show', $rabbaniyeen) : route('events.index'), 'button' => 'اسأل سلمة: كيف يبدأ ابني؟', 'message' => 'أودّ أن أعرف كيف يبدأ ابني في برنامج ربانيين لحفظ القرآن الكريم.', 'code' => 'WEB-RB'],
        ['key' => 'umrah', 'title' => 'عمرة الفتيان بصحبة أبي بلج', 'label' => 'فعاليات بيرحاء · رجب ١٤٤٨هـ', 'copy' => 'تودّعه فتًى… ويعود إليك وقد طاف بالبيت وصحب الكبار.', 'photo' => 'images/umrah-siyada-1448/hero.jpg', 'url' => $umrah ? route('events.show', $umrah) : route('events.index'), 'button' => 'احجز مقعد ابنك عبر سلمة', 'message' => 'أودّ تسجيل ابني في عمرة رجب ١٤٤٨هـ مع أبي بلج.', 'code' => 'WEB-UMRAH'],
        ['key' => 'coffee', 'title' => 'قهوة بيرحاء', 'label' => 'للفتيان من ١٣ إلى ١٨ سنة', 'copy' => 'أخيرًا… مكانٌ يحبّه ابنك، وتطمئنّ أنت حين يكون فيه.', 'photo' => 'images/coffee-byruha-hero.webp', 'url' => route('coffee'), 'button' => 'اسأل سلمة: متى يزوركم ابني؟', 'message' => 'أودّ أن أعرف متى يزوركم ابني في قهوة بيرحاء.', 'code' => 'WEB-COFFEE'],
    ];
@endphp

@section('content')
    <section aria-labelledby="destinations-title" class="mx-auto max-w-7xl px-4 py-8 sm:px-7 lg:py-14">
        <header class="mb-7 max-w-3xl lg:mb-10">
            <p class="mb-2 text-sm font-bold text-[#267458] dark:text-[#a8d9ca]">بِيرُحاء إبراء · سلطنة عُمان</p>
            <h1 id="destinations-title" class="font-heading text-4xl font-black leading-tight lg:text-6xl">كلُّ البرامج بقيادة <span class="text-[#896121] dark:text-[#f0cc78]">أبي بلج</span></h1>
        </header>
        <div class="grid gap-5 lg:grid-cols-3">
            @foreach ($destinations as $destination)
                @php($assistantUrl = 'https://wa.me/'.config('coffee.whatsapp_number').'?text='.rawurlencode("السلام عليكم، أتيتُ من موقع بيرحاء، و".$destination['message']."\n— رمز: ".$destination['code']))
                <article data-home-destination="{{ $destination['key'] }}" class="flex flex-col overflow-hidden rounded-3xl bg-white shadow-sm ring-1 ring-[#123329]/12 dark:bg-[#10241e] dark:ring-white/12">
                    <a href="{{ $destination['url'] }}" aria-label="{{ $destination['title'] }}" class="block">
                        <img src="{{ asset($destination['photo']) }}" alt="" @if (!$loop->first) loading="lazy" @endif class="aspect-[16/10] w-full object-cover">
                    </a>
                    <div class="flex grow flex-col items-start p-5">
                        <p class="text-sm font-bold text-[#267458] dark:text-[#a8d9ca]">{{ $destination['label'] }}</p>
                        <h2 class="mt-1 font-heading text-2xl font-bold"><a href="{{ $destination['url'] }}">{{ $destination['title'] }}</a></h2>
                        <p class="mt-3 mb-5 grow leading-7 text-[#526c61] dark:text-[#b6cbbf]">{{ $destination['copy'] }}</p>
                        <a href="{{ $assistantUrl }}" target="_blank" rel="noopener noreferrer" class="inline-flex min-h-11 items-center rounded-full bg-[#123329] px-4 text-sm font-bold text-white focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-[#009060] dark:bg-[#f0cc78] dark:text-[#123329]">{{ $destination['button'] }}</a>
                    </div>
                </article>
            @endforeach
        </div>
    </section>
@endsection
