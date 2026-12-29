(() => {
    const home = document.getElementById('apda-home');
    if (!home) return;

    const agenda = home.querySelector('#agenda');
    const filter = agenda.querySelector('.filters');
    const trigger = filter.querySelector('summary');
    const options = filter.querySelectorAll('[data-filter]');
    const title = agenda.querySelector('h2');
    const events = agenda.querySelector('#events');
    const more = agenda.querySelector('.more');
    const empty = agenda.querySelector('.no-events');
    const groups = Array.from(events.querySelectorAll('ul[data-date]'), list => ({
        list, rows: Array.from(list.children),
    }));
    let selected = 'all';
    let expanded = false;

    function matches(row, value) {
        if (value === 'past') return row.classList.contains('past');
        return row.classList.contains('future') && (value === 'all' || row.classList.contains(value));
    }

    function update() {
        let count = 0;
        let hasMore = false;
        for (const {list, rows} of groups) {
            const visible = rows.filter(row => matches(row, selected));
            if (count >= 6 && visible.length) hasMore = true;
            list.hidden = !visible.length || (count >= 6 && !expanded);
            for (const row of rows) row.hidden = !visible.includes(row);
            count += visible.length;
        }
        empty.hidden = count > 0;
        events.hidden = !count;
        more.hidden = !hasMore;
        more.textContent = expanded ? 'Show fewer' : 'More dates';
        more.setAttribute('aria-expanded', String(expanded));
    }

    for (const option of options) {
        const value = option.dataset.filter;
        option.disabled = value !== 'all' && !groups.some(group => group.rows.some(row => matches(row, value)));
        option.addEventListener('click', () => {
            selected = value;
            expanded = false;
            for (const button of options) button.setAttribute('aria-pressed', String(button === option));
            title.textContent = value === 'all' ? 'Upcoming events' : value === 'online' ? 'Online events' : option.textContent;
            update();
            filter.open = false;
            trigger.focus({preventScroll: true});
        });
    }
    filter.hidden = !groups.length;
    filter.addEventListener('keydown', event => {
        if (event.key === 'Escape') {
            filter.open = false;
            trigger.focus();
        } else if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
            event.preventDefault();
            filter.open = true;
            const choices = Array.from(options).filter(option => !option.disabled);
            const current = choices.indexOf(event.target);
            const next = event.key === 'ArrowDown' ? current + 1 : (current < 1 ? choices.length - 1 : current - 1);
            choices[next % choices.length].focus();
        }
    });
    for (const type of ['click', 'focusin']) {
        document.addEventListener(type, event => {
            if (filter.open && !filter.contains(event.target)) filter.open = false;
        });
    }
    events.addEventListener('keydown', event => {
        const details = event.target.closest('details[open]');
        if (event.key === 'Escape' && details) {
            details.open = false;
            details.querySelector('summary').focus();
        }
    });
    more.addEventListener('click', () => {
        const before = more.getBoundingClientRect().top;
        expanded = !expanded;
        update();
        // On collapse keep the control in reach even on a long mobile list.
        if (!expanded) window.scrollBy(0, more.getBoundingClientRect().top - before);
    });
    update();
})();
