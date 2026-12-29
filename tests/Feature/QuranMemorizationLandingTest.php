<?php

use App\Enums\EventEnrollmentStatus;
use App\Modules\Events\Models\Event;

function quranLandingEvent(): Event
{
    return Event::query()->where('slug', 'quran-memorization-2027')->sole();
}

test('the Quran course uses one canonical interest only landing page', function (): void {
    $event = quranLandingEvent();
    $message = 'https://wa.me/'.config('coffee.whatsapp_number').'?text='.rawurlencode('السلام عليكم يا سلمة، أودّ أن أسجّل اهتمامي بدورة «كيف أحفظ القرآن؟» لابني.');

    $response = $this->get(route('events.show', $event))
        ->assertOk()
        ->assertViewIs('pages.public.site.events.landings.quran-memorization-2027')
        ->assertSee('lang="ar" dir="rtl"', false)
        ->assertSeeInOrder([
            'كيف أحفظ القرآن؟',
            'جدول ابنك هذا الأسبوع',
            'ماذا سيتعلّم ابنك؟',
            'لمن هذه الدورة ومن يقدمها؟',
            'كيف ستعمل الخطة؟',
            'أين تُقام الدورة؟',
            'لماذا تثق بهذه الخطة؟',
            'الرسوم والتسجيل',
            'أكمل يوم ابنك في بيرحاء',
            'محفظة ابنك في قهوة بيرحاء',
            'الوجبة الخفيفة',
            'الغداء',
            'المبيت، ومعه العشاء',
            'واليوم التالي: إبراء التي لا تُرى من الطريق',
            'ملعب بيرحاء',
            'أن يحمل ابنك كتاب الله: حلمٌ يبدأ بخطة.',
        ])
        ->assertSee('الأربعاء ٦ يناير ٢٠٢٧م')
        ->assertSee('الصفوف من السابع إلى الثاني عشر')
        ->assertSee('الذكور فقط')
        ->assertSee('إبداء الاهتمام لا يعني حجز المقعد')
        ->assertSee('لا عقد · لا التزام · لا دفع')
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
        ->assertDontSee(rawurlencode('[Q-'), false)
        ->assertDontSee(route('customer.events.show', $event), false);

    $media = 'images/quran-memorization-2027/';
    foreach ([
        'byruhaa-logo.webp', 'salma.webp', 'course-poster.jpg', 'course-video.mp4',
        'instructor.webp', 'learn-plan.svg', 'learn-retention.svg', 'learn-barrier.svg',
        'booklet.svg', 'coffee-counter.webp', 'coffee-logo.webp', 'snack.svg',
        'lunch.svg', 'overnight.svg', 'ibra-safari.webp', 'playing-field.webp',
    ] as $filename) {
        $this->assertFileExists(public_path($media.$filename));
        $response->assertSee(asset($media.$filename), false);
    }
    $this->assertFileExists(public_path($media.'camp-illustration.svg'));

    $this->get(route('events.index'))
        ->assertOk()
        ->assertSee(route('events.show', $event).'#course-interest', false);
});

test('the Quran course hides interest submissions outside the interest-only stage', function (EventEnrollmentStatus $status): void {
    $event = quranLandingEvent();
    $event->update(['enrollment_status' => $status]);

    $this->get(route('events.show', $event))
        ->assertOk()
        ->assertSee('استقبال الاهتمام غير متاح حاليًا')
        ->assertDontSee('data-course-interest', false)
        ->assertDontSee('data-course-sticky', false)
        ->assertDontSee(rawurlencode('أودّ أن أسجّل اهتمامي'), false)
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
