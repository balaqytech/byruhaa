(() => {
    const slots = [...document.querySelectorAll('[data-course-slot]')];
    const tip = document.getElementById('course-week-tip');
    const labels = ['فارغة', 'حفظ', 'مراجعة'];
    const arabicNumber = new Intl.NumberFormat('ar-OM');

    for (const slot of slots) {
        slot.addEventListener('click', () => {
            const state = (Number(slot.dataset.courseSlot) + 1) % labels.length;
            slot.dataset.courseSlot = String(state);
            slot.textContent = state === 0 ? '—' : labels[state];
            slot.setAttribute('aria-label', slot.dataset.courseTime + ': ' + labels[state]);
            const count = slots.filter((cell) => Number(cell.dataset.courseSlot) !== 0).length;
            tip.textContent = count
                ? 'مواعيد ابنك مع القرآن هذا الأسبوع: ' + arabicNumber.format(count)
                : 'اضغط أي خانة فارغة، وضع فيها وقتًا لابنك مع القرآن.';
        });
    }

    const sticky = document.querySelector('[data-course-sticky]');
    if (!sticky || !('IntersectionObserver' in window)) return;
    const visible = new Map();
    const actionable = [...document.querySelectorAll('[data-course-interest]')].filter((link) => !sticky.contains(link));
    const observer = new IntersectionObserver((entries) => {
        for (const entry of entries) {
            visible.set(entry.target, entry.isIntersecting);
        }
        sticky.hidden = [...visible.values()].some(Boolean);
    });

    const video = document.querySelector('.course-film video');
    if (video) observer.observe(video);

    for (const link of actionable) {
        observer.observe(link);
    }
})();
