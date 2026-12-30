// Derive the compact jump menu from the current rulebook, including future sections.
(() => {
    const book = document.querySelector('.apda-rulebook');
    const contents = book?.querySelector('nav');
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
    contents.after(jump);
})();
