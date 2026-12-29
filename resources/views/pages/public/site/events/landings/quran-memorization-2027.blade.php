@extends('layouts.event-landing')

@php
    $bodyClass = 'quran-course';
    $media = 'images/quran-memorization-2027/';
    $metaImage = asset($media.'course-poster.jpg');
    $title = 'كيف أحفظ القرآن؟ | دورة عملية مع أبي بلج';
    $metaDescription = 'دورة عملية في مخيم بيرحاء بإبراء، للذكور من الصف السابع إلى الثاني عشر، يخرج منها ابنك بخطة للحفظ والمراجعة صمّمها بنفسه.';
    $interestOpen = $event->canExpressInterest() && $event->enrollment_status === \App\Enums\EventEnrollmentStatus::InterestOpen;
    $scheduleText = $event->schedule_text ?: 'يُعلن الموعد عند اعتماده.';
    $priceText = \App\Support\Money\MoneyFactory::formatMinorUnits($event->price_baisa, $event->currency).' '.($event->currency === 'OMR' ? 'ر.ع.' : $event->currency);
    $salma = 'https://wa.me/'.config('coffee.whatsapp_number').'?text=';
    $interestMessage = $salma.rawurlencode('السلام عليكم يا سلمة، أودّ أن أسجّل اهتمامي بدورة «كيف أحفظ القرآن؟» لابني.');
    $askUrl = $salma.rawurlencode('السلام عليكم يا سلمة، أودّ أن أسأل عن دورة «كيف أحفظ القرآن؟» لابني.');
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
    <link rel="stylesheet" href="{{ asset('css/quran-memorization-2027.css') }}">
@endpush

@section('content')
    <header class="course-header">
        <div class="course-wrap course-header-inner">
            <a href="{{ route('home') }}" class="course-brand" aria-label="الرئيسة - بيرحاء">
                <img src="{{ asset($media.'byruhaa-logo.webp') }}" alt="" width="46" height="46">
                <span>بيرحاء <small>إبراء، سلطنة عُمان</small></span>
            </a>
            <nav aria-label="أقسام الدورة">
                <a href="#course-learn">عن الدورة</a>
                <a href="#course-place">المكان والموعد</a>
                <a href="#course-extras">أكمل يومه</a>
            </nav>
            <a href="{{ route('events.index') }}" class="course-events-link">الفعاليات ←</a>
        </div>
    </header>

    <main id="course-main">
        <section class="course-reel" aria-labelledby="course-title">
            <div class="course-wrap course-reel-grid">
                <div class="course-reel-copy">
                    <h1 id="course-title">كيف أحفظ القرآن؟<span>خطة عملية سهلة ومجربة</span></h1>
                    <p class="course-lede">يخرج ابنك من هذه الدورة بخطةٍ للحفظ صمّمها بنفسه، تراعي مدرسته ومذاكرته، وتجعل للمراجعة نصيبها من كل أسبوع.</p>
                    <div class="course-facts">
                        <div><strong>{{ $scheduleText }}</strong><span>{{ $event->location ?: 'مخيم بيرحاء، إبراء' }}</span></div>
                        <div><strong>الصفوف ٧ – ١٢</strong><span>للذكور فقط</span><strong class="course-approved-price">{{ $priceText }}</strong><span>رسوم الاشتراك</span></div>
                    </div>
                    @if ($interestOpen)
                        <a class="course-cta" data-course-interest href="{{ $interestMessage }}" target="_blank" rel="noopener noreferrer">
                            <img src="{{ asset($media.'salma.webp') }}" alt="" width="48" height="48">
                            <span>سجّل اهتمامك مع سلمة<small>دون عقد أو التزام أو دفع</small></span>
                        </a>
                    @else
                        <span class="course-state" role="status">إبداء الاهتمام غير متاح حاليًا.</span>
                    @endif
                    <p class="course-note">سلمة مساعد بيرحاء الذكي في واتساب، ويسجّل الأبناءَ أولياءُ أمورهم.</p>
                </div>
                <figure class="course-film" aria-labelledby="course-video-caption">
                    <video src="{{ asset($media.'course-video.mp4') }}" poster="{{ asset($media.'course-poster.jpg') }}" controls playsinline preload="metadata" width="720" height="1280" aria-label="فيديو موجز عن أهداف دورة كيف أحفظ القرآن مع أبي بلج"></video>
                    <figcaption id="course-video-caption">
                        <strong>لمحة عن الدورة في ثوانٍ</strong>
                        <span>شاهد الفيديو، ثم <a href="{{ $askUrl }}" target="_blank" rel="noopener noreferrer">اسأل سلمة عمّا تشاء</a>.</span>
                        <span class="course-video-update">تنبيه: الفئة المعتمدة حاليًا هي الذكور من الصف السابع إلى الثاني عشر، خلافًا للفئة الموضحة في النسخة الأصلية من الفيديو.</span>
                    </figcaption>
                </figure>
            </div>
        </section>

        <section class="course-band course-week" aria-labelledby="course-week-title">
            <div class="course-wrap course-week-grid">
                <div>
                    <h2 id="course-week-title">جدول ابنك هذا الأسبوع</h2>
                    <p>كيف يجد ابنك وقتًا للقرآن بين مدرسته ومذاكرته؟ جرّب معه هذا الجدول. اضغط أي خانة لتخصّصها للحفظ أو المراجعة، ثم اضغط مرة أخرى لتغييرها.</p>
                    <p class="course-note">هذه تجربة توضيحية، وليست جدول الدورة أو تسجيلًا لبيانات ابنك.</p>
                </div>
                <div class="course-sheet">
                    <div class="course-table-scroll" tabindex="0" aria-label="جدول أيام الأسبوع التفاعلي">
                        <table>
                            <caption class="course-visually-hidden">جدول أسبوعي تجريبي من الأحد إلى الخميس</caption>
                            <thead>
                                <tr>
                                    <th scope="col">الوقت</th>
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
                                                <td>
                                                    <button type="button" data-course-slot="{{ $state }}" data-course-time="{{ $days[$dayIndex] }}، {{ $time }}" aria-label="{{ $days[$dayIndex] }}، {{ $time }}: {{ $labels[$state] }}">{{ $state === 0 ? '—' : $labels[$state] }}</button>
                                                </td>
                                            @endforeach
                                        @else
                                            <td colspan="5" class="{{ $value === 'مدرسة' ? 'course-school' : 'course-study' }}">{{ $value }}</td>
                                        @endif
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                    <div class="course-sheet-footer">
                        <p id="course-week-tip" role="status" aria-live="polite">اضغط أي خانة فارغة، وضع فيها وقتًا لابنك مع القرآن.</p>
                        <div class="course-legend"><span>حفظ</span><span>مراجعة</span></div>
                    </div>
                </div>
            </div>
        </section>

        <section class="course-learn course-band" id="course-learn" aria-labelledby="course-learn-title">
            <div class="course-wrap">
                <h2 id="course-learn-title">ماذا سيتعلّم ابنك؟</h2>
                <div class="course-learning-list">
                    <article>
                        <img src="{{ asset($media.'learn-plan.svg') }}" alt="" width="100" height="100" loading="lazy">
                        <h3>خطة حفظ مرنة</h3>
                        <p>تناسب وقته بين المدرسة والمذاكرة دون ضغط.</p>
                    </article>
                    <article>
                        <img src="{{ asset($media.'learn-retention.svg') }}" alt="" width="100" height="100" loading="lazy">
                        <h3>تقنيات التثبيت</h3>
                        <p>طرق عملية ومجربة تثبّت ما حفظه، وتنظّم مراجعته.</p>
                    </article>
                    <article>
                        <img src="{{ asset($media.'learn-barrier.svg') }}" alt="" width="100" height="100" loading="lazy">
                        <h3>كسر الحاجز النفسي</h3>
                        <p>كيف يصير الحفظ موعدًا يحبّه، لا واجبًا يثقل عليه.</p>
                    </article>
                </div>
            </div>
        </section>

        <section class="course-who course-band" id="course-who" aria-labelledby="course-who-title">
            <div class="course-wrap course-who-grid">
                <div>
                    <h2 id="course-who-title">لمن هذه الدورة ومن يقدمها؟</h2>
                    <p class="course-grades"><strong>٧ – ١٢</strong><span>طلاب الصفوف من السابع إلى الثاني عشر، الذكور فقط (المرحلة الذهبية لبناء العادات).</span></p>
                    <h3>عبدالله بن عامر العيسري (أبو بلج)</h3>
                    <p>يكتب ويحاضر في حفظ القرآن وتحفيظه منذ رمضان ١٤٢٩هـ.</p>
                    <ul class="course-credentials">
                        <li>ألّف «الطفل والقرآن» في جزأين، و«كيف أُحفِّظ ابني القرآن؟».</li>
                        <li>أسّس برنامج «ربانيين» لحفظ القرآن الكريم، ويشرف عليه.</li>
                        <li>قدّم دورة «كيف أحفظ القرآن في ٤ خطوات مجربة».</li>
                        <li>خاض بنفسه تجربة برنامج «مكنون» في الحفظ المتقن، ومنها كثيرٌ مما سيتعلّمه ابنك.</li>
                    </ul>
                    <a class="course-text-link" href="{{ $salma.rawurlencode('السلام عليكم يا سلمة، أودّ أن أسأل عن دورة «كيف أحفظ القرآن؟» والمدرّب أبي بلج.') }}" target="_blank" rel="noopener noreferrer">اسأل سلمة عن الدورة والمدرب ←</a>
                </div>
                <figure class="course-instructor">
                    <img src="{{ asset($media.'instructor.webp') }}" alt="أبو بلج، مقدم الدورة، يقرأ من المصحف" loading="lazy">
                    <figcaption>أبو بلج · مقدّم الدورة</figcaption>
                </figure>
            </div>
        </section>

        <section class="course-how course-band" aria-labelledby="course-how-title">
            <div class="course-wrap">
                <h2 id="course-how-title">كيف ستعمل الخطة؟</h2>
                <ol class="course-steps">
                    @foreach ([
                        ['١. يحضر الدورة', 'يتعلّم القواعد الذهبية للخطة، ويطبّقها عمليًّا.', [], []],
                        ['٢. يصمّم جدوله', 'جدولٌ شخصي بناه بنفسه على وقته وقدرته.', [2, 9, 16], [12, 19, 21]],
                        ['٣. يبدأ فورًا', 'يخرج من القاعة وقد جرّب الطريقة على مقطعٍ حفظه.', [0, 2, 4, 6, 8, 10, 12, 14, 16, 18, 20, 22], [1, 3, 5, 7, 9, 11, 13, 15, 17, 19, 21, 23]],
                    ] as [$heading, $description, $memorize, $review])
                        <li>
                            <div class="course-step-grid" aria-hidden="true">
                                @for ($i = 0; $i < 24; $i++)
                                    <span class="{{ in_array($i, $memorize, true) ? 'memorize' : (in_array($i, $review, true) ? 'review' : '') }}"></span>
                                @endfor
                            </div>
                            <h3>{{ $heading }}</h3>
                            <p>{{ $description }}</p>
                        </li>
                    @endforeach
                </ol>
            </div>
        </section>

        <section class="course-place course-band" id="course-place" aria-labelledby="course-place-title">
            <div class="course-wrap">
                <h2 id="course-place-title">أين تُقام الدورة؟</h2>
                <dl>
                    <div><dt>الموقع</dt><dd><strong>{{ $event->location ?: 'مخيم بيرحاء، إبراء' }}</strong><span>بيئة شبابية ملهمة ومحفزة</span></dd></div>
                    <div><dt>التاريخ والوقت</dt><dd><strong>{{ $scheduleText }}</strong></dd></div>
                </dl>
            </div>
        </section>

        <section class="course-why course-band" aria-labelledby="course-why-title">
            <div class="course-wrap course-why-grid">
                <div>
                    <h2 id="course-why-title">لماذا تثق بهذه الخطة؟</h2>
                    <ul class="course-why-list">
                        <li><h3>خطة مجربة</h3><p>أثبتت نجاحها مع عشرات الطلاب سابقًا.</p></li>
                        <li><h3>كتيب عملي (مطبوع وPDF)</h3><p>فيه جداول المتابعة اليومية، فتتابع ابنك بها في البيت.</p></li>
                        <li><h3>تطبيق عملي مباشر</h3><p>داخل القاعة، فيرى ابنك النتيجة قبل أن يغادر.</p></li>
                    </ul>
                    <a class="course-text-link" href="{{ $salma.rawurlencode('السلام عليكم يا سلمة، أودّ أن أسأل عن الكتيّب والخطة في دورة «كيف أحفظ القرآن؟».') }}" target="_blank" rel="noopener noreferrer">اسأل سلمة عن الكتيّب والخطة ←</a>
                </div>
                <figure class="course-booklet">
                    <img src="{{ asset($media.'booklet.svg') }}" alt="رسم للكتيب العملي وجدول المتابعة اليومية" width="350" height="400" loading="lazy">
                    <figcaption>جدول المتابعة اليومية</figcaption>
                </figure>
            </div>
        </section>

        <section class="course-register course-band" id="course-interest" aria-labelledby="course-interest-title">
            <div class="course-wrap course-register-grid">
                <div class="course-ticket">
                    <img src="{{ asset($media.'byruhaa-logo.webp') }}" alt="" width="64" height="64" loading="lazy">
                    <p>كيف أحفظ القرآن؟</p>
                    <strong>{{ $priceText }}</strong>
                    <span>رسوم الاشتراك في الدورة</span>
                    <span>{{ $interestOpen ? 'إبداء الاهتمام' : 'ترقّب الإعلان' }}</span>
                    <span>{{ $scheduleText }}</span>
                    <span>{{ $event->location ?: 'مخيم بيرحاء، إبراء' }}</span>
                    <div class="course-ticket-rule"></div>
                    <small>{{ $interestOpen ? 'لا عقد · لا التزام · لا دفع' : 'استقبال الاهتمام غير متاح حاليًا' }}</small>
                </div>
                <div>
                    <h2 id="course-interest-title">الرسوم والتسجيل</h2>
                    @if ($interestOpen)
                        <p>الباب الآن مفتوحٌ لتسجيل الاهتمام. وليس فيه عقدٌ ولا التزامٌ ولا دفع. إنما نسجّل اسمك لتكون لك أولوية التسجيل حين يُفتح بابه.</p>
                        <h3>ما البيانات التي نحتاجها؟</h3>
                        <ul class="course-credentials">
                            <li>اسم وليّ الأمر ورقمه.</li>
                            <li>اسم ابنه وصفّه.</li>
                            <li>إذن وليّ الأمر بالتواصل معه حين يفتح باب التسجيل.</li>
                        </ul>
                        <p class="course-note">إبداء الاهتمام لا يعني حجز المقعد. رسوم الدورة معتمدة، ولا تُدفع إلا عند فتح التسجيل الفعلي.</p>
                        <a class="course-cta course-cta-green" data-course-interest href="{{ $interestMessage }}" target="_blank" rel="noopener noreferrer">
                            <img src="{{ asset($media.'salma.webp') }}" alt="" width="48" height="48"><span>سجّل اهتمامك مع سلمة<small>عبر واتساب</small></span>
                        </a>
                    @else
                        <p role="status">استقبال الاهتمام غير متاح حاليًا. اسأل سلمة عن المستجدّات.</p>
                        <a class="course-text-link" href="{{ $askUrl }}" target="_blank" rel="noopener noreferrer">اسأل سلمة ←</a>
                    @endif
                </div>
            </div>
        </section>

        <section class="course-extras course-band" id="course-extras" aria-labelledby="course-extras-title">
            <div class="course-wrap">
                <h2 id="course-extras-title">أكمل يوم ابنك في بيرحاء</h2>
                <p class="course-extras-intro">يمكنك التعرّف إلى ما يُقترح ليكمل يومه في بيرحاء. وكل اختيارٍ مستقلٌّ عن غيره. هذه خيارات مقترحة، تُعلن تفاصيلها وأسعارها وآلية حجزها بعد اعتمادها؛ ولا تُحجز أو تُدفع الآن.</p>
                <div class="course-wallet">
                    <img class="course-coffee-photo" src="{{ asset($media.'coffee-counter.webp') }}" alt="من منضدة قهوة بيرحاء" loading="lazy">
                    <div>
                        <img class="course-coffee-logo" src="{{ asset($media.'coffee-logo.webp') }}" alt="قهوة بيرحاء" loading="lazy">
                        <h3>محفظة ابنك في قهوة بيرحاء</h3>
                        <p>تشحنها أنت بما تراه، وينفق منها هو. فيتعلّم كيف يدبّر ماله وهو في مكانٍ تعرفه.</p>
                        <ol>
                            <li>تفتح الحساب باسمك، وتضيف ابنك.</li>
                            <li>تشحن المحفظة بالمبلغ الذي تختاره.</li>
                            <li>يطلب ابنك ما يحبّ ببطاقته.</li>
                        </ol>
                        <p class="course-note">تُعلن آلية إتاحة المحفظة ضمن مسار الدورة بعد اعتمادها.</p>
                    </div>
                </div>
                <h3 class="course-extra-title">ثم أكمل يومه</h3>
                <div class="course-extra-list">
                    @foreach ([
                        ['snack.svg', 'الوجبة الخفيفة', 'تنتظره وقت الاستراحة، فيعود إلى الدرس نشيطًا.'],
                        ['lunch.svg', 'الغداء', 'يتغدّى في بيرحاء مع أهل الدورة، فلا تحمل همَّ غدائه.'],
                        ['overnight.svg', 'المبيت، ومعه العشاء', 'يتعشّى ويبيت في بيرحاء، ويصبح قريبًا من رحلة الغد.'],
                    ] as [$image, $heading, $description])
                        <article>
                            <img src="{{ asset($media.$image) }}" alt="" width="320" height="190" loading="lazy">
                            <div><h4>{{ $heading }}</h4><p>{{ $description }}</p><span>تفاصيل وأسعار تُعتمد لاحقًا</span></div>
                        </article>
                    @endforeach
                </div>
                <article class="course-trip">
                    <img src="{{ asset($media.'ibra-safari.webp') }}" alt="عالم سفاري في إبراء من الجو، وخلفه الجبال" loading="lazy">
                    <div>
                        <h3>واليوم التالي: إبراء التي لا تُرى من الطريق</h3>
                        <ol><li>عالم سفاري</li><li>السباخ وبيوتها القديمة</li><li>قصور المنزفة</li></ol>
                        <p>يومٌ واحد يبدؤه ابنك بين الحيوان والنخيل، ويختمه بين جدرانٍ تحفظ تاريخ إبراء.</p>
                        <p class="course-note">رحلة مقترحة، وليست حجزًا مؤكّدًا.</p>
                    </div>
                </article>
                <div class="course-also">
                    <div><h3>وفي بيرحاء أيضًا</h3><p>ملعبٌ يلعب فيه ابنك مع أصحابه، مقابل القهوة مباشرة.</p><p>ولدينا مزيد</p></div>
                    <figure><img src="{{ asset($media.'playing-field.webp') }}" alt="ملعب بيرحاء المعشّب وقت الغروب" loading="lazy"><figcaption>ملعب بيرحاء</figcaption></figure>
                </div>
            </div>
        </section>

        <section class="course-end course-band" aria-labelledby="course-end-title">
            <div class="course-wrap">
                <h2 id="course-end-title">أن يحمل ابنك كتاب الله: حلمٌ يبدأ بخطة.</h2>
                <p>دعه يضعها بيده، وكن أنت أول من يسأله عنها.</p>
                @if ($interestOpen)
                    <a class="course-cta" data-course-interest href="{{ $interestMessage }}" target="_blank" rel="noopener noreferrer">
                        <img src="{{ asset($media.'salma.webp') }}" alt="" width="48" height="48"><span>سجّل اهتمامك مع سلمة<small>دون عقد أو التزام أو دفع</small></span>
                    </a>
                    <p class="course-note">إبداء الاهتمام من وليّ الأمر، عبر واتساب.</p>
                @endif
            </div>
        </section>
    </main>

    <footer class="course-footer">
        <div class="course-wrap">
            <a href="{{ route('home') }}" class="course-brand"><img src="{{ asset($media.'byruhaa-logo.webp') }}" alt="" width="46" height="46"><span>بيرحاء <small>إبراء، سلطنة عُمان</small></span></a>
            <a href="{{ $askUrl }}" target="_blank" rel="noopener noreferrer">اسأل سلمة، مساعد بيرحاء الذكي <bdi dir="ltr">+{{ config('coffee.whatsapp_number') }}</bdi></a>
        </div>
    </footer>

    @if ($interestOpen)
        <aside class="course-sticky-interest" data-course-sticky hidden aria-label="إبداء الاهتمام">
            <span><strong>كيف أحفظ القرآن؟</strong><small>إبداء الاهتمام دون دفع</small></span>
            <a class="course-cta course-cta-green" data-course-interest href="{{ $interestMessage }}" target="_blank" rel="noopener noreferrer"><img src="{{ asset($media.'salma.webp') }}" alt="" width="40" height="40">سجّل اهتمامك</a>
        </aside>
    @endif
@endsection

@push('scripts')
    <script defer src="{{ asset('js/quran-memorization-2027.js') }}"></script>
@endpush
