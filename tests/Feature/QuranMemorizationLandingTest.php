<?php

use App\Enums\EventEnrollmentStatus;
use App\Modules\Events\Models\Event;

function quranLandingEvent(): Event
{
    return Event::query()->where('slug', 'quran-memorization-2027')->sole();
}

test('the Quran course presents the original concise interest landing without private details', function (): void {
    $event = quranLandingEvent();
    $message = 'https://wa.me/'.config('coffee.whatsapp_number').'?text='.rawurlencode('السلام عليكم. أريد أن أسجل اهتمامي بدورة «كيف أحفظ القرآن؟» لابني.');

    $response = $this->get(route('events.show', $event))
        ->assertOk()
        ->assertViewIs('pages.public.site.events.landings.quran-memorization-2027')
        ->assertSee('lang="ar" dir="rtl"', false)
        ->assertSeeInOrder([
            '<video ',
            'الدورة كلها في ثلث دقيقة',
            'id="course-title"',
            'خطة عملية سهلة ومجربة',
            'جدول ابنك هذا الأسبوع',
            'ماذا سيتعلّم ابنك؟',
            'لمن هذه الدورة ومن يقدمها؟',
            'أين تُقام الدورة؟',
            'الرسوم والتسجيل',
            'أن يحمل ابنك كتاب الله: حلمٌ يبدأ بخطة.',
        ], false)
        ->assertSee('الأربعاء ٦ يناير ٢٠٢٧م')
        ->assertSee('من التاسعة ضحى إلى الواحدة ظهرًا')
        ->assertSee('أول ٤٠ مسجّلًا عند فتح التسجيل لهم الأولوية في طرح الأسئلة')
        ->assertDontSee('بعد صلاة العصر')
        ->assertSee('الصفوف من السابع إلى الثاني عشر')
        ->assertSee('الذكور فقط')
        ->assertSee('إبداء الاهتمام لا يعني حجز المقعد')
        ->assertSee('دون عقد أو التزام أو دفع')
        ->assertSee('href="'.$message.'"', false)
        ->assertSee('data-course-slot="1"', false)
        ->assertSee('data-course-slot="0"', false)
        ->assertSee('data-course-slot="2"', false)
        ->assertSee(asset('js/quran-memorization-2027.js'), false)
        ->assertSee(asset('css/quran-memorization-2027.css'), false)
        ->assertSee('4.900 ر.ع.')
        ->assertSee('رسوم الدورة معتمدة، ولا تُدفع إلا عند فتح التسجيل الفعلي')
        ->assertSee('الفئة المعتمدة حاليًا هي الذكور من الصف السابع إلى الثاني عشر')
        ->assertDontSee('احجز مقعد ابنك')
        ->assertDontSee('افتح محفظة ابنك')
        ->assertDontSee('أكمل يوم ابنك في بيرحاء')
        ->assertDontSee('الوجبة الخفيفة')
        ->assertDontSee('هل سيحفظ القرآن في هذه الدورة؟')
        ->assertDontSee('التسجيل المبكر')
        ->assertDontSee('autoplay', false)
        ->assertDontSee(rawurlencode('[Q-'), false)
        ->assertDontSee(route('customer.events.show', $event), false);

    $media = 'images/quran-memorization-2027/';
    foreach ([
        'byruhaa-logo.webp', 'salma.webp', 'course-cover.webp', 'course-video.mp4',
        'instructor.webp', 'learn-plan.svg', 'learn-retention.svg', 'learn-barrier.svg',
    ] as $filename) {
        $this->assertFileExists(public_path($media.$filename));
        $response->assertSee(asset($media.$filename), false);
    }
    $this->assertFileExists(public_path($media.'camp-illustration.svg'));

    foreach ([
        'السلام عليكم. شاهدت مقطع دورة «كيف أحفظ القرآن؟»، وأريد أن أعرف تفاصيلها.',
        'السلام عليكم. أريد أن أعرف المدرب الذي يقدم دورة «كيف أحفظ القرآن؟».',
        'السلام عليكم. أريد أن أعرف كتيب الدورة، وكيف يضع ابني خطته.',
        'السلام عليكم. عندي سؤال عن دورة «كيف أحفظ القرآن؟».',
        'السلام عليكم. أريد أن أعرف موعد دورة «كيف أحفظ القرآن؟» ومكانها.',
        'السلام عليكم. اطلعت على رسوم الدورة، وأريد أن أسجل اهتمامي بها لابني.',
        'السلام عليكم. قرأت صفحة الدورة كاملة، وأريد أن أسجل اهتمامي بها لابني.',
        'السلام عليكم. سجل اهتمامي بدورة «كيف أحفظ القرآن؟».',
    ] as $text) {
        $response->assertSee('href="https://wa.me/'.config('coffee.whatsapp_number').'?text='.rawurlencode($text).'"', false);
    }

    // Every retained content section contains a section-context WhatsApp interest action.
    preg_match_all('/<section\b[^>]*>(.*?)<\/section>/s', $response->getContent(), $sections);
    expect($sections[1])->toHaveCount(7);
    foreach ($sections[1] as $section) {
        expect($section)->toContain('data-course-interest', 'https://wa.me/');
    }

    $css = file_get_contents(public_path('css/quran-memorization-2027.css'));
    expect($css)->toContain('#067a4e', '#045a3a', '#e8f4ed', '#ffc928', '#0b5f70', '#cf1730', '#ed670c', '#1a1a2e');
    foreach ([
        'tajawal-500-arabic.woff2', 'tajawal-500-latin.woff2',
        'tajawal-700-arabic.woff2', 'tajawal-700-latin.woff2',
        'tajawal-900-arabic.woff2', 'tajawal-900-latin.woff2',
        'lalezar-400-arabic.woff2', 'lalezar-400-latin.woff2',
    ] as $font) {
        $this->assertFileExists(public_path('fonts/quran-memorization-2027/'.$font));
        expect($css)->toContain($font);
    }

    // The public page is concise; the assistant retains the rich event description.
    expect($event->description_html)->toContain('هل سيحفظ القرآن في هذه الدورة؟');

    $this->get(route('events.index'))
        ->assertOk()
        ->assertSee(route('events.show', $event).'#course-interest', false);
});

test('the Quran course hides interest submissions outside the interest-only stage', function (EventEnrollmentStatus $status): void {
    $event = quranLandingEvent();
    $event->update(['enrollment_status' => $status, 'requires_contract' => false]);

    $this->get(route('events.show', $event))
        ->assertOk()
        ->assertSee('استقبال الاهتمام غير متاح حاليًا')
        ->assertSee('اسأل سلمة عن الدورة')
        ->assertDontSee('data-course-interest', false)
        ->assertDontSee('data-course-sticky', false)
        ->assertDontSee(rawurlencode('أريد أن أسجل اهتمامي'), false)
        ->assertDontSee(route('customer.events.show', $event), false);
})->with([EventEnrollmentStatus::BookingClosed, EventEnrollmentStatus::BookingOpen]);

test('the Quran landing reflects staff schedule updates without a hardcoded old date', function (): void {
    $event = quranLandingEvent();
    $event->update(['schedule_text' => 'موعد جديد معتمد', 'price_baisa' => 5500]);

    $this->get(route('events.show', $event))
        ->assertOk()
        ->assertSee('موعد جديد معتمد')
        ->assertSee('5.500 ر.ع.')
        ->assertDontSee('4.900 ر.ع.')
        ->assertDontSee('٦ يناير ٢٠٢٧م');
});
