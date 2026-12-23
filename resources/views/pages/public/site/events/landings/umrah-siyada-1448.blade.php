@php
    $whatsapp = 'https://wa.me/'.config('coffee.whatsapp_number').'?text=';
    $ask = fn (string $message) => $whatsapp.rawurlencode('السلام عليكم يا سلمة، '.$message."\n— رمز: WEB-UMRAH");
    $booking = $ask('أود حجز مقعد لابني في عمرة السيادة ١٤٤٨.');
    $questions = [
        'من يشرف على ابني؟' => 'من يشرف على الفتيان في عمرة السيادة، وكم عدد المشرفين؟',
        'أين السكن في مكة؟' => 'أين يسكن الفتيان في مكة في عمرة السيادة؟',
        'هل يحمل ابني جواله؟' => 'هل يُسمح لابني بحمل جواله في عمرة السيادة؟',
        'ابني في الصف العاشر' => 'ابني في الصف العاشر، فهل يُقبل في عمرة السيادة؟',
        'عندي أكثر من ابن' => 'أريد تسجيل أكثر من ابن في عمرة السيادة، فكيف يكون السعر؟',
        'هل يمكن تأجيل الدفع؟' => 'هل يمكن تأجيل دفع رسوم عمرة السيادة إلى موعد الراتب؟',
    ];
    $itinerary = [
        ['٤ يناير · عصرًا', 'الوصول إلى قهوة بيرحاء', 'استقبال في إبراء ومشروب يختاره ابنك.', 'coffee'],
        ['٤ يناير · بعد العشاء', 'سينما بيرحاء سباعية الأبعاد', 'تجربة سينمائية مع رفاق الرحلة.', 'cinema'],
        ['ليلة الثلاثاء', 'المبيت في بيرحاء', 'استعداد لبرنامج اليوم التالي.', 'stay'],
        ['٥ يناير · صباحًا', 'دورة أبي بلج في مهارات الحياة', 'قصص ودروس من صحبته لأهل العلم.', 'hall'],
        ['٥ يناير · ظهرًا', 'عالم سفاري وقصور المنزفة والبيت العود', 'جولة في إبراء وتاريخها.', 'safari'],
        ['٦–٧ يناير', 'شدّ الرحال إلى مكة', 'الانطلاق قبل الفجر وأداء العمرة عند الوصول.', 'haram'],
        ['أيام الإقامة في مكة', 'أيام الحرم', 'تهجّد وفجر في الحرم ودورات صباحية وجولات.', 'circle'],
        ['١٢ يناير', 'زيارة المدينة المنوّرة', 'زيارة المسجد النبوي ضمن برنامج الرحلة.', null],
    ];
    $early = $availableDiscounts->firstWhere('name', 'التسجيل المبكر');
    $group = $availableDiscounts->firstWhere('name', 'سعر المجموعات');
    $omr = fn (int $baisa) => strtr(number_format($baisa / 1000, $baisa % 1000 === 0 ? 0 : 3, '٫', ''), array_combine(range(0, 9), ['٠','١','٢','٣','٤','٥','٦','٧','٨','٩']));
@endphp

@extends('layouts.public', ['title' => $title, 'metaDescription' => $metaDescription, 'metaImage' => asset('images/umrah-siyada-1448/hero.jpg')])

@section('content')
<div class="bg-[#f9f4e8] text-[#123329]">
    <header x-data="{ paused: false }" class="relative isolate grid min-h-svh items-end overflow-hidden bg-[#073a2e] text-white">
        <img src="{{ asset('images/umrah-siyada-1448/hero.jpg') }}" alt="فتيان بيرحاء بلباس الإحرام أمام الكعبة" fetchpriority="high" class="absolute inset-0 -z-20 size-full object-cover object-[center_45%]">
        <video x-ref="heroVideo" autoplay muted loop playsinline preload="metadata" aria-hidden="true" class="absolute inset-0 -z-20 size-full object-cover object-center motion-reduce:hidden">
            <source src="{{ asset('images/umrah-siyada-1448/hero.mp4') }}" type="video/mp4" media="(prefers-reduced-motion: no-preference)">
        </video>
        <div class="absolute inset-0 -z-10 bg-gradient-to-t from-[#041e17] via-[#041e17]/45 to-transparent"></div>
        <div class="mx-auto w-full max-w-6xl px-5 pt-12 pb-20 md:px-10">
            <p class="font-bold text-[#f0cc78]">عمرة السيادة · رجب ١٤٤٨هـ</p>
            <h1 class="mt-3 max-w-2xl font-heading text-4xl font-black leading-tight sm:text-6xl">رحلةٌ يذكرها ابنك عمرَه كلَّه</h1>
            <p class="mt-4 max-w-xl leading-7">من بيرحاء في إبراء إلى البيت العتيق، بصحبة أبي بلج، لفتيان الصفوف من السابع إلى التاسع.</p>
            <a href="{{ $ask('أود الاستفسار عن عمرة السيادة ١٤٤٨.') }}" target="_blank" rel="noopener noreferrer" class="mt-6 inline-flex min-h-12 items-center rounded-full bg-[#f0cc78] px-6 font-bold text-[#123329]">اسأل سلمة، مساعدنا الذكي</a>
        </div>
        <button type="button" x-cloak x-on:click="if ($refs.heroVideo.paused) { $refs.heroVideo.play().catch(() => {}); } else { $refs.heroVideo.pause(); }" x-on:play.window="if ($event.target === $refs.heroVideo) paused = false" x-on:pause.window="if ($event.target === $refs.heroVideo) paused = true" class="absolute start-5 bottom-5 rounded-full border border-white/50 bg-black/60 px-4 py-2 text-sm font-bold text-white motion-reduce:hidden">
            <span x-text="paused ? 'تشغيل فيديو الخلفية' : 'إيقاف فيديو الخلفية'">إيقاف فيديو الخلفية</span>
        </button>
    </header>
    <div class="bg-[#123329] px-4 py-4 text-center text-sm font-bold text-[#f0cc78]">٤ يناير ٢٠٢٧ · خمس ليالٍ في مكة · ٤٠ مقعدًا فقط</div>

    <section class="mx-auto grid max-w-6xl gap-6 px-5 py-12 md:grid-cols-2 md:items-center md:px-10">
        <img src="{{ asset('images/umrah-siyada-1448/leader.jpg') }}" alt="أبو بلج مع فتيان الرحلة السابقة" loading="lazy" class="aspect-video w-full rounded-2xl object-cover">
        <div><h2 class="font-heading text-3xl font-bold">أبو بلج بين فتيانه</h2><p class="mt-3 leading-7">يصحبهم في الطريق، وفي الحرم، وفي الحلقة.</p></div>
    </section>

    <section class="mx-auto max-w-6xl px-5 pb-12 md:px-10">
        <h2 class="font-heading text-3xl font-bold">ثماني محطّات في الرحلة</h2>
        <ol class="mt-6 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            @foreach ($itinerary as [$date, $name, $description, $photo])
                <li class="overflow-hidden rounded-2xl bg-white ring-1 ring-[#123329]/10">
                    @if ($photo)
                        <img src="{{ asset('images/umrah-siyada-1448/'.$photo.'.jpg') }}" alt="" loading="lazy" class="aspect-video w-full object-cover">
                    @endif
                    <div class="p-4"><p class="text-sm font-bold text-[#19684f]">{{ $date }}</p><h3 class="mt-1 font-heading text-xl font-bold">{{ $name }}</h3><p class="mt-2 text-sm leading-6">{{ $description }}</p></div>
                </li>
            @endforeach
        </ol>
    </section>

    <section class="bg-[#123329] text-[#fff7e2]">
        <div class="mx-auto max-w-6xl px-5 py-12 md:px-10">
            <h2 class="font-heading text-3xl font-bold text-[#f0cc78]">في مقعدٍ واحد</h2>
            <p class="mt-3 max-w-3xl leading-8">مبيت في بيرحاء، ولقاءات مع أبي بلج، ونقل ذهابًا وإيابًا، وخمس ليالٍ في مكة تشمل برنامجًا تربويًا في رحاب الحرم، وزيارة المدينة المنوّرة.</p>
        </div>
    </section>

    <section class="mx-auto grid max-w-6xl gap-6 px-5 py-12 md:grid-cols-2 md:items-center md:px-10">
        <div><h2 class="font-heading text-3xl font-bold">خماسية السكينة في رحاب مكة</h2><p class="mt-3 leading-8">العبادة في الحرم، والعلم في حلقة القرآن، والعمل في خدمة المجموعة، واللعب بصحبة الرفاق، والنوم والصحة للرعاية والراحة.</p></div>
        <img src="{{ asset('images/umrah-siyada-1448/quran.jpg') }}" alt="حلقة القرآن في رحلة ١٤٤٧" loading="lazy" class="aspect-video w-full rounded-2xl object-cover">
    </section>

    <section class="mx-auto grid max-w-6xl gap-6 px-5 pb-12 md:grid-cols-2 md:items-center md:px-10">
        <img src="{{ asset('images/umrah-siyada-1448/mosque.jpg') }}" alt="أبو بلج وفتيان الرحلة قرب المسجد الحرام" loading="lazy" class="aspect-video w-full rounded-2xl object-cover">
        <div><h2 class="font-heading text-3xl font-bold">كلمة قائد الرحلة</h2><blockquote class="mt-3 border-s-4 border-[#b8893a] ps-4 leading-8">أبناؤكم أمانةٌ في أعناقنا قبل أن يكونوا ركّابًا في حافلتنا. لا نأخذهم إلى مكة ليروا البيت فحسب، بل ليروا أنفسهم في نوره.</blockquote><p class="mt-3 font-bold">عبدالله بن عامر العيسري · أبو بلج</p></div>
    </section>

    <section class="bg-[#eee4cb]">
        <div class="mx-auto max-w-6xl px-5 py-12 md:px-10">
            <h2 class="font-heading text-3xl font-bold">رسوم المقعد</h2>
            <div class="mt-6 grid gap-4 md:grid-cols-3">
                @if ($early && $remainingSeats > 0)
                    <div class="rounded-2xl bg-[#123329] p-5 text-white"><h3>التسجيل المبكر</h3><strong class="mt-2 block text-3xl text-[#f0cc78]">{{ $omr($event->price_baisa - $early->amount_baisa) }} ر.ع</strong><p class="mt-2 text-sm">حتى ٢٦ ديسمبر ٢٠٢٦ أو نفاد المقاعد.</p></div>
                @endif
                @if ($group && $remainingSeats >= 3)
                    <div class="rounded-2xl bg-white p-5"><h3>المجموعات</h3><strong class="mt-2 block text-3xl">{{ $omr($event->price_baisa - $group->amount_baisa) }} ر.ع</strong><p class="mt-2 text-sm">للفرد عند تسجيل ثلاثة فأكثر معًا. يُطبّق سعر المجموعة وحده.</p></div>
                @endif
                <div class="rounded-2xl bg-white p-5"><h3>السعر الأساسي</h3><strong class="mt-2 block text-3xl">{{ $omr($event->price_baisa) }} ر.ع</strong></div>
            </div>
            <aside class="mt-6 rounded-2xl bg-white p-5 ring-1 ring-[#123329]/10" aria-labelledby="umrah-health-requirements">
                <h3 id="umrah-health-requirements" class="font-heading text-xl font-bold">الاشتراطات الصحية والتطعيمات الإلزامية</h3>
                <p class="mt-2 leading-7">يلتزم المعتمرون بالاشتراطات الصحية للسلطات السعودية. ويشترط في هذه الرحلة تلقي لقاح الحمى الشوكية النيسرية للبالغين والأطفال من عمر سنة فأكبر قبل السفر بعشرة أيام على الأقل.</p>
                <p class="mt-2 leading-7">تبلغ مدة صلاحية اللقاح المقترن خمس سنوات، واللقاح متعدد السكريات ثلاث سنوات.</p>
                <p class="mt-2 text-sm leading-6"><a href="https://www.moh.gov.sa/HealthAwareness/Pilgrims-Health/Documents/Health-Regulations-Umrah.pdf" target="_blank" rel="noopener noreferrer" class="font-bold underline decoration-[#b8893a] underline-offset-4">الاشتراطات الصحية للعمرة من وزارة الصحة السعودية</a></p>
            </aside>
            @if ($remainingSeats > 0)
                <a href="{{ $booking }}" target="_blank" rel="noopener noreferrer" class="mt-5 inline-flex min-h-12 items-center rounded-full bg-[#123329] px-6 font-bold text-white">احجز مقعد ابنك عبر سلمة</a>
            @else
                <p class="mt-5 font-bold">نفدت المقاعد المتاحة.</p>
            @endif
        </div>
    </section>

    <section class="mx-auto max-w-6xl px-5 py-12 md:px-10">
        <h2 class="font-heading text-3xl font-bold">الباقي عند سلمة</h2>
        <p class="mt-2">اختر سؤالك لمتابعة الحديث في واتساب.</p>
        <ul class="mt-5 grid gap-3 sm:grid-cols-2">
            @foreach ($questions as $label => $question)
                <li><a href="{{ $ask($question) }}" target="_blank" rel="noopener noreferrer" class="flex min-h-12 items-center rounded-xl bg-white px-4 font-bold underline decoration-[#b8893a] underline-offset-4">{{ $label }}</a></li>
            @endforeach
        </ul>
        <img src="{{ asset('images/umrah-siyada-1448/games.jpg') }}" alt="ألعاب بيرحاء" loading="lazy" class="mt-7 aspect-[3/1] w-full rounded-2xl object-cover">
    </section>
</div>
@endsection

@section('whatsapp-assistant')
    <x-whatsapp-floating-button :whatsapp-url="$ask('أود الاستفسار عن عمرة السيادة ١٤٤٨.')" />
@endsection
