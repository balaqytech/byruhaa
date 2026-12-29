@extends('layouts.public', ['title' => $title, 'metaDescription' => $metaDescription])

@php
    $destinations = [
        ['key' => 'rabbaniyeen', 'title' => 'ربانيين', 'label' => 'برنامج حفظ القرآن للفتيان', 'copy' => 'حقّق حلمك: ابنك يحفظ كتاب الله، فيسكن النور صدره ويستقيم خُلُقه.', 'photo' => 'images/umrah-siyada-1448/quran.jpg', 'url' => $rabbaniyeen ? route('events.show', $rabbaniyeen) : route('events.index'), 'button' => 'اسأل سلمة: كيف يبدأ ابني؟', 'message' => 'أودّ أن أعرف كيف يبدأ ابني في برنامج ربانيين لحفظ القرآن الكريم.', 'code' => 'WEB-RB'],
        [
            'key' => 'quran-course',
            'title' => $quranCourse?->name ?? 'فعاليات بيرحاء',
            'label' => $quranCourse?->schedule_text ?? 'تجارب تعليمية وتربوية',
            'copy' => $quranCourse?->excerpt ?? 'اكتشف برامج بيرحاء وفعالياتها القادمة.',
            'photo' => $quranCourse ? 'images/quran-memorization-2027/instructor.webp' : 'images/quran-memorization-2027/camp-illustration.svg',
            'url' => $quranCourse ? route('events.show', $quranCourse) : route('events.index'),
            'button' => $quranCourse?->enrollment_status === \App\Enums\EventEnrollmentStatus::InterestOpen ? 'تعرّف إلى الدورة وأبدِ اهتمامك' : ($quranCourse ? 'تعرّف إلى الدورة' : 'تعرّف إلى الفعاليات'),
            'buttonUrl' => $quranCourse?->enrollment_status === \App\Enums\EventEnrollmentStatus::InterestOpen
                ? route('events.show', $quranCourse).'#course-interest'
                : ($quranCourse ? route('events.show', $quranCourse) : route('events.index')),
        ],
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
                @php($assistantUrl = $destination['buttonUrl'] ?? 'https://wa.me/'.config('coffee.whatsapp_number').'?text='.rawurlencode("السلام عليكم، أتيتُ من موقع بيرحاء، و".$destination['message']."\n— رمز: ".$destination['code']))
                <article data-home-destination="{{ $destination['key'] }}" class="flex flex-col overflow-hidden rounded-3xl bg-white shadow-sm ring-1 ring-[#123329]/12 dark:bg-[#10241e] dark:ring-white/12">
                    <a href="{{ $destination['url'] }}" aria-label="{{ $destination['title'] }}" class="block">
                        <img src="{{ asset($destination['photo']) }}" alt="" @if (!$loop->first) loading="lazy" @endif class="aspect-[16/10] w-full object-cover">
                    </a>
                    <div class="flex grow flex-col items-start p-5">
                        <p class="text-sm font-bold text-[#267458] dark:text-[#a8d9ca]">{{ $destination['label'] }}</p>
                        <h2 class="mt-1 font-heading text-2xl font-bold"><a href="{{ $destination['url'] }}">{{ $destination['title'] }}</a></h2>
                        <p class="mt-3 mb-5 grow leading-7 text-[#526c61] dark:text-[#b6cbbf]">{{ $destination['copy'] }}</p>
                        @if ($destination['key'] === 'quran-course' && $quranCourse?->enrollment_status === \App\Enums\EventEnrollmentStatus::InterestOpen)
                            <p class="mb-5 text-sm font-bold text-[#267458] dark:text-[#a8d9ca]">
                                @if ($quranCourse->price_baisa > 0)
                                    رسوم الدورة <x-money :amount-baisa="$quranCourse->price_baisa" :currency="$quranCourse->currency" /> ·
                                @endif
                                إبداء الاهتمام فقط · دون دفع
                            </p>
                        @endif
                        <a href="{{ $assistantUrl }}" @unless (isset($destination['buttonUrl'])) target="_blank" rel="noopener noreferrer" @endunless class="inline-flex min-h-11 items-center rounded-full bg-[#123329] px-4 text-sm font-bold text-white focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-[#009060] dark:bg-[#f0cc78] dark:text-[#123329]">{{ $destination['button'] }}</a>
                    </div>
                </article>
            @endforeach
        </div>
    </section>
@endsection
