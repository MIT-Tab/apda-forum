(() => {
    const home = document.getElementById('apda-home');
    if (!home) return;

    const agenda = home.querySelector('#agenda');
    const filter = agenda.querySelector('.filters');
    const trigger = filter.querySelector('summary');
    const options = filter.querySelectorAll('[data-filter]');
    const title = agenda.querySelector('h2');
    const table = agenda.querySelector('table');
    const more = agenda.querySelector('.more');
    const empty = agenda.querySelector('.no-events');
    const groups = Array.from(table.tBodies, body => ({
        body,
        month: body.querySelector('.month'),
        date: body.querySelector('.date'),
        rows: Array.from(body.querySelectorAll('.event')),
    }));
    let selected = 'all';
    let expanded = false;

    function matches(row, value) {
        if (value === 'past') return row.classList.contains('past');
        return row.classList.contains('future') && (value === 'all' || row.classList.contains(value));
    }

    function update() {
        let count = 0;
        let lastMonth = '';
        let hasMore = false;
        for (const {body, month, date, rows} of groups) {
            const visible = rows.filter(row => matches(row, selected));
            if (count >= 6 && visible.length) hasMore = true;
            body.hidden = !visible.length || (count >= 6 && !expanded);
            if (body.hidden) continue;

            month.hidden = body.dataset.month === lastMonth;
            month.classList.toggle('subsequent', count > 0);
            lastMonth = body.dataset.month;
            for (const row of rows) row.hidden = !visible.includes(row);
            // The first event on a shared date may have been filtered out.
            visible[0].prepend(date);
            date.rowSpan = visible.length;
            count += visible.length;
        }
        empty.hidden = count > 0;
        table.hidden = !count;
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
        }
    });
    for (const type of ['click', 'focusin']) {
        document.addEventListener(type, event => {
            if (filter.open && !filter.contains(event.target)) filter.open = false;
        });
    }
    more.addEventListener('click', () => {
        expanded = !expanded;
        update();
        if (!expanded) more.scrollIntoView({block: 'nearest'});
    });
    update();

    const speeches = home.querySelectorAll('.speeches button');
    const explain = home.querySelector('#explain');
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
