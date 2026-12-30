// Derive the compact jump menu from the current rulebook, including future sections.
function initRulebook() {
    const book = document.querySelector('.apda-rulebook');
    const contents = book?.querySelector('nav');
    // Back may restore an HTML snapshot without live event listeners.
    book?.querySelector('.apda-jump-bar')?.remove();
    if (!contents || book.querySelector('.apda-jump')) return;
    const chapters = [...contents.querySelectorAll('a[href^="#"]')].filter(
        link => link.hash && document.getElementById(link.hash.slice(1))
    );
    if (!chapters.length) return;
    const jump = document.createElement('details');
    jump.className = 'apda-jump';
    const heading = document.createElement('summary');
    heading.textContent = 'Jump to section';
    jump.append(heading);
    for (const chapter of chapters) {
        const link = document.createElement('a');
        link.href = chapter.hash;
        link.textContent = chapter.textContent;
        link.addEventListener('click', () => { jump.open = false; });
        jump.append(link);
    }
    jump.addEventListener('keydown', event => {
        if (event.key === 'Escape') {
            jump.open = false;
            heading.focus();
        }
    });
    // The full contents already provides these links at the top of the page.
    // Keep a compact version in reach once the reader has scrolled past it.
    const bar = document.createElement('div');
    bar.className = 'apda-jump-bar';
    bar.append(jump);
    contents.after(bar);
    if (!window.IntersectionObserver) return;
    jump.hidden = true;
    const observer = new IntersectionObserver(([entry]) => {
        jump.hidden = entry.boundingClientRect.bottom > 0;
        if (jump.hidden) jump.open = false;
    });
    observer.observe(contents);
    document.addEventListener('apda:site-pjax-swapped', () => observer.disconnect(), { once: true });
}

initRulebook();
document.addEventListener('apda:site-pjax-swapped', initRulebook);
