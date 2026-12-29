(() => {
    const chart = document.getElementById('speaking-times');
    if (!chart) return;
    const speeches = chart.querySelectorAll('button');
    const explain = chart.querySelector('#speech-description');
    for (const button of speeches) {
        button.addEventListener('click', () => {
            const open = button.getAttribute('aria-expanded') !== 'true';
            for (const other of speeches) other.setAttribute('aria-expanded', String(open && other === button));
            const name = document.createElement('strong');
            name.textContent = button.title;
            explain.replaceChildren(name, ' ' + button.dataset.description);
            explain.hidden = !open;
        });
    }
})();
