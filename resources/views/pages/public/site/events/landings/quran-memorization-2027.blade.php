@extends('layouts.event-landing')

@php
    $bodyClass = 'quran-course';
    $media = 'images/quran-memorization-2027/';
    $metaImage = asset($media.'course-cover.webp');
    $title = 'كيف أحفظ القرآن؟ | دورة عملية مع أبي بلج';
    $metaDescription = 'دورة عملية في مخيم بيرحاء بإبراء، للذكور من الصف السابع إلى الثاني عشر، يخرج منها ابنك بخطة للحفظ والمراجعة صمّمها بنفسه.';
    $interestOpen = $event->canExpressInterest() && $event->enrollment_status === \App\Enums\EventEnrollmentStatus::InterestOpen;
    $scheduleText = $event->schedule_text ?: ($event->event_date?->locale('ar')->translatedFormat('l j F Y') ?? 'يُعلن الموعد عند اعتماده.');
    $feeAmount = \App\Support\Money\MoneyFactory::formatMinorUnits($event->price_baisa, $event->currency);
    $feeCurrency = $event->currency === 'OMR' ? 'ريال عُماني' : $event->currency;
    $priceText = $feeAmount.' '.($event->currency === 'OMR' ? 'ر.ع.' : $event->currency);
    $salma = 'https://wa.me/'.config('coffee.whatsapp_number').'?text=';
    $inquiryMessage = 'السلام عليكم. عندي سؤال عن دورة «كيف أحفظ القرآن؟».';
    $interestMessages = [
        'video' => 'السلام عليكم. شاهدت مقطع دورة «كيف أحفظ القرآن؟»، وأريد أن أعرف تفاصيلها.',
        'hero' => 'السلام عليكم. أريد أن أسجل اهتمامي بدورة «كيف أحفظ القرآن؟» لابني.',
        'why' => 'السلام عليكم. أريد أن أعرف كتيب الدورة، وكيف يضع ابني خطته.',
        'who' => 'السلام عليكم. أريد أن أعرف المدرب الذي يقدم دورة «كيف أحفظ القرآن؟».',
        'place' => 'السلام عليكم. أريد أن أعرف موعد دورة «كيف أحفظ القرآن؟» ومكانها.',
        'fee' => 'السلام عليكم. اطلعت على رسوم الدورة، وأريد أن أسجل اهتمامي بها لابني.',
        'end' => 'السلام عليكم. قرأت صفحة الدورة كاملة، وأريد أن أسجل اهتمامي بها لابني.',
        'sticky' => 'السلام عليكم. سجل اهتمامي بدورة «كيف أحفظ القرآن؟».',
    ];
    $askUrl = $salma.rawurlencode($inquiryMessage);
    $ctaUrl = fn (string $context): string => $salma.rawurlencode($interestOpen ? $interestMessages[$context] : $inquiryMessage);
    $floatingWhatsappUrl = $askUrl;
    $days = ['الأحد', 'الإثنين', 'الثلاثاء', 'الأربعاء', 'الخميس'];
    $rows = [
        ['بعد الفجر', [1, 0, 1, 0, 1]],
        ['الصباح', 'مدرسة'],
        ['العصر', 'مذاكرة'],
        ['بعد المغرب', [0, 1, 0, 1, 0]],
        ['قبل النوم', [2, 2, 0, 2, 0]],
    ];
    $labels = ['فارغة', 'حفظ', 'مراجعة'];
@endphp

@push('head')
    <link rel="stylesheet" href="{{ asset('css/quran-memorization-2027.css').'?v=1.16.4' }}">
@endpush

@section('content')
    <main id="course-main">
        <section class="course-reel" aria-label="فيديو الدورة">
            <div class="course-in course-reel-grid">
                <a class="course-logo" href="{{ route('home') }}" aria-label="الرئيسة - بيرحاء">
                    <img src="{{ asset($media.'byruhaa-logo.webp') }}" alt="" width="44" height="44">
                    بيرحاء
                </a>
                <figure class="course-film">
                    <video src="{{ asset($media.'course-video.mp4') }}" poster="{{ asset($media.'course-cover.webp') }}" controls playsinline preload="metadata" width="720" height="1280" aria-label="فيديو يلخّص دورة كيف أحفظ القرآن؟" aria-describedby="course-video-update"></video>
                    <figcaption id="course-video-update">تنبيه: الفئة المعتمدة حاليًا هي الذكور من الصف السابع إلى الثاني عشر.</figcaption>
                </figure>
                <div class="course-reel-text">
                    <h2>الدورة كلها في ثلث دقيقة</h2>
                    <p>شاهد الفيديو، ثم اسأل سلمة عمّا تشاء، فيجيبك{{ $interestOpen ? ' ويسجّل اهتمامك' : '' }}.</p>
                    <x-quran-course-cta :url="$ctaUrl('video')" :interest-open="$interestOpen" />
                </div>
            </div>
        </section>

        <section class="course-hero" aria-labelledby="course-title">
            <div class="course-in">
                <div class="course-hero-grid">
                    <div>
                        <h1 id="course-title">كيف أحفظ القرآن؟ <span>خطة عملية سهلة ومجربة</span></h1>
                        <p class="course-sub">يخرج ابنك من هذه الدورة بخطةٍ للحفظ صمّمها بنفسه، تراعي مدرسته ومذاكرته، وتجعل للمراجعة نصيبها من كل أسبوع.</p>
                        <x-quran-course-cta :url="$ctaUrl('hero')" :interest-open="$interestOpen" />
                        @if ($interestOpen)
                            <p class="course-guard">سلمة مساعد بيرحاء الذكي في واتساب، ويسجّل الأبناءَ أولياءُ أمورهم.</p>
                            <p class="course-guard">إبداء الاهتمام فقط؛ دون عقد أو التزام أو دفع.</p>
                        @else
                            <p class="course-guard" role="status">استقبال الاهتمام غير متاح حاليًا.</p>
                        @endif
                    </div>
                    <div class="course-sheet">
                        <h2>جدول ابنك هذا الأسبوع</h2>
                        <table aria-label="جدول أسبوعي تجريبي من الأحد إلى الخميس">
                            <thead>
                                <tr>
                                    <th scope="col" class="course-time-heading">الوقت</th>
                                    @foreach ($days as $day)
                                        <th scope="col">{{ $day }}</th>
                                    @endforeach
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($rows as [$time, $value])
                                    <tr>
                                        <th scope="row">{{ $time }}</th>
                                        @if (is_array($value))
                                            @foreach ($value as $dayIndex => $state)
                                                <td><button type="button" data-course-slot="{{ $state }}" data-course-time="{{ $days[$dayIndex] }}، {{ $time }}" aria-label="{{ $days[$dayIndex] }}، {{ $time }}: {{ $labels[$state] }}">{{ $state === 0 ? '—' : $labels[$state] }}</button></td>
                                            @endforeach
                                        @else
                                            <td colspan="5" class="{{ $value === 'مدرسة' ? 'course-school' : 'course-study' }}">{{ $value }}</td>
                                        @endif
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                        <p id="course-week-tip" role="status" aria-live="polite">اضغط أي خانة فارغة، وضع فيها وقتًا لابنك مع القرآن.</p>
                    </div>
                </div>
            </div>
        </section>

        <section class="course-learn" id="course-learn" aria-labelledby="course-learn-title">
            <h2 id="course-learn-title">ماذا سيتعلّم ابنك؟</h2>
            @foreach ([
                ['learn-plan.svg', 'خطة حفظ مرنة', 'تناسب وقته بين المدرسة والمذاكرة دون ضغط.'],
                ['learn-retention.svg', 'تقنيات التثبيت', 'طرق عملية ومجربة تثبّت ما حفظه، وتنظّم مراجعته.'],
                ['learn-barrier.svg', 'كسر الحاجز النفسي', 'كيف يصير الحفظ موعدًا يحبّه، لا واجبًا يثقل عليه.'],
            ] as [$image, $heading, $description])
                <article class="course-learning-row">
                    <div class="course-in">
                        <img src="{{ asset($media.$image) }}" alt="" width="104" height="104" loading="lazy">
                        <h3>{{ $heading }}</h3>
                        <p>{{ $description }}</p>
                    </div>
                </article>
            @endforeach
            <div class="course-band course-learning-action">
                <div class="course-in">
                    <x-quran-course-cta :url="$ctaUrl('why')" :interest-open="$interestOpen" />
                </div>
            </div>
        </section>

        <section class="course-who" id="course-who" aria-labelledby="course-who-title">
            <div>
                <h2 id="course-who-title">لمن هذه الدورة ومن يقدمها؟</h2>
                <strong class="course-big" dir="ltr">٧ – ١٢</strong>
                <p class="course-class">طلاب الصفوف من السابع إلى الثاني عشر، الذكور فقط (المرحلة الذهبية لبناء العادات).</p>
                <h3>عبدالله بن عامر العيسري (أبو بلج)</h3>
                <p class="course-class">يكتب ويحاضر في حفظ القرآن وتحفيظه منذ رمضان ١٤٢٩هـ.</p>
                <x-quran-course-cta :url="$ctaUrl('who')" :interest-open="$interestOpen" tone="dark" />
            </div>
            <img src="{{ asset($media.'instructor.webp') }}" alt="أبو بلج، مقدم الدورة، يقرأ من المصحف" loading="lazy">
        </section>

        <section class="course-place course-band" id="course-place" aria-labelledby="course-place-title">
            <div class="course-in">
                <h2 id="course-place-title">أين تُقام الدورة؟</h2>
                <dl>
                    <div><dt>الموقع</dt><dd><strong>{{ $event->location ?: 'مخيم بيرحاء، إبراء' }}</strong>بيئة شبابية ملهمة ومحفزة</dd></div>
                    <div><dt>التاريخ والوقت</dt><dd><strong>{{ $scheduleText }}</strong></dd></div>
                </dl>
                <x-quran-course-cta :url="$ctaUrl('place')" :interest-open="$interestOpen" />
            </div>
        </section>

        <section class="course-fee course-band" id="course-interest" aria-labelledby="course-interest-title">
            <div class="course-in course-ticket">
                <div class="course-stub" @if ($event->price_baisa > 0) aria-label="رسوم الاشتراك {{ $priceText }}" @endif>
                    <span>رسوم الاشتراك</span>
                    @if ($event->price_baisa > 0)
                        <strong dir="ltr">{{ $feeAmount }}</strong>
                        <em>{{ $feeCurrency }}</em>
                        <p>{{ $priceText }}</p>
                    @else
                        <strong class="course-pending-fee">تُحدّد لاحقًا</strong>
                    @endif
                    @if ($interestOpen)
                        <p class="course-fee-note">إبداء الاهتمام مجاني</p>
                    @endif
                </div>
                <div>
                    <h2 id="course-interest-title">الرسوم والتسجيل</h2>
                    @if ($interestOpen)
                        <p>الباب الآن مفتوحٌ لتسجيل الاهتمام، وليس فيه عقدٌ ولا التزامٌ ولا دفع.</p>
                        <p>إنما نسجّل اسمك لتكون لك أولوية التسجيل حين يُفتح بابه.</p>
                        <p>أول ٤٠ مسجّلًا عند فتح التسجيل لهم الأولوية في طرح الأسئلة في ختام الدورة.</p>
                        <p class="course-registration-note">إبداء الاهتمام لا يعني حجز المقعد. {{ $event->price_baisa > 0 ? 'رسوم الدورة معتمدة، ولا تُدفع إلا عند فتح التسجيل الفعلي.' : 'تُعلن الرسوم بعد اعتمادها.' }}</p>
                    @else
                        <p role="status">استقبال الاهتمام غير متاح حاليًا. اسأل سلمة عن المستجدّات.</p>
                    @endif
                    <x-quran-course-cta :url="$ctaUrl('fee')" :interest-open="$interestOpen" tone="dark" />
                </div>
            </div>
        </section>

        <section class="course-end course-band" aria-labelledby="course-end-title">
            <div class="course-in">
                <h2 id="course-end-title">أن يحمل ابنك كتاب الله: حلمٌ يبدأ بخطة.</h2>
                <p>دعه يضعها بيده، وكن أنت أول من يسأله عنها.</p>
                <x-quran-course-cta :url="$ctaUrl('end')" :interest-open="$interestOpen" />
                @if ($interestOpen)
                    <p class="course-guard">إبداء الاهتمام من وليّ الأمر، عبر واتساب.</p>
                @endif
            </div>
        </section>
    </main>

    <footer class="course-footer course-band">
        <div class="course-in">
            <span>بيرحاء، إبراء، سلطنة عُمان</span>
            <a class="course-footer-ask" href="{{ $askUrl }}" target="_blank" rel="noopener noreferrer">
                <img class="course-sal" src="{{ asset($media.'salma.webp') }}" alt="" width="76" height="76" loading="lazy">
                <span>اسأل سلمة، مساعد بيرحاء الذكي<small>واتساب <bdi dir="ltr">+{{ config('coffee.whatsapp_number') }}</bdi></small></span>
            </a>
        </div>
    </footer>

    @if ($interestOpen)
        <aside class="course-sticky-interest" data-course-sticky hidden aria-label="إبداء الاهتمام">
            <span><small>رسوم الاشتراك</small><strong>{{ $event->price_baisa > 0 ? $priceText : 'تُحدّد لاحقًا' }}</strong><small>لا دفع الآن</small></span>
            <x-quran-course-cta :url="$ctaUrl('sticky')" :interest-open="true" compact />
        </aside>
    @endif
@endsection

@push('scripts')
    <script defer src="{{ asset('js/quran-memorization-2027.js').'?v=1.16.4' }}"></script>
@endpush
