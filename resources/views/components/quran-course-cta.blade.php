@props(['url', 'interestOpen' => false, 'tone' => 'yellow', 'compact' => false])

<a class="course-cta {{ $tone === 'dark' ? 'course-cta-dark' : '' }}"
    @if ($interestOpen) data-course-interest @else data-course-inquiry @endif
    href="{{ $url }}" target="_blank" rel="noopener noreferrer">
    <img class="course-sal" src="{{ asset('images/quran-memorization-2027/salma.webp') }}" alt="" width="40" height="40">
    {{ $interestOpen ? ($compact ? 'سجّل اهتمامك' : 'سجّل اهتمامك مع سلمة') : 'اسأل سلمة عن الدورة' }}
</a>
