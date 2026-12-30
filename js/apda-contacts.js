// The school directory is an editor-maintained WordPress table. Keep its real
// links and ordering, and leave unfamiliar tables alone.
function prepareContacts(table) {
    if (table.tHead) return table.classList.contains('school-contacts');
    const [header, ...entries] = table.rows;
    const labels = ['Name', 'Point of Contact', 'Team Point of Contact'];
    if (!entries.length || header.cells.length !== labels.length ||
        labels.some((label, i) => header.cells[i].textContent.trim() !== label) ||
        entries.some(row => row.cells.length !== labels.length)) return;

    const head = table.createTHead().insertRow();
    for (const label of ['School', 'Student contact', 'Debate team']) {
        const cell = document.createElement('th');
        cell.scope = 'col';
        cell.textContent = label;
        head.append(cell);
    }
    header.remove();
    table.classList.add('school-contacts');
    for (const row of entries) {
        const team = row.cells[2];
        const link = document.createElement('div');
        link.className = 'school-team';
        link.append(...team.childNodes);
        team.append(link);
    }
    return true;
}

function initSchoolContacts() {
    const table = document.querySelector('.apda-reading-contacts .wp-block-table table');
    if (!table || table.tBodies.length !== 1 || !prepareContacts(table)) return;
    // A history snapshot may already have the mobile layout. Use its original
    // links and rebuild the lookup from the URL at the current width.
    const head = table.tHead.rows[0];
    const schools = Array.from(table.tBodies[0].rows, row => {
        const [school, student, team] = row.cells;
        const link = row.querySelector('.school-team');
        team.append(link);
        const text = [school, student, team].map(cell => cell.textContent.trim()).join(' ').toLowerCase();
        return {row, school, team, link, text};
    });
    const narrow = window.matchMedia('(max-width: 760px)');
    function arrange() {
        head.lastElementChild.hidden = narrow.matches;
        for (const {school, team, link} of schools) {
            (narrow.matches ? school : team).append(link);
            team.hidden = narrow.matches;
        }
    }
    arrange();
    narrow.addEventListener('change', arrange);
    document.addEventListener('apda:site-pjax-swapped', () => narrow.removeEventListener('change', arrange), { once: true });

    const tools = document.createElement('div');
    document.querySelector('.apda-reading-contacts .school-lookup')?.remove();
    tools.className = 'school-lookup';
    const search = document.createElement('input');
    search.type = 'search';
    search.placeholder = 'Find a school or student';
    search.setAttribute('aria-label', search.placeholder);
    const count = document.createElement('output');
    count.setAttribute('aria-live', 'polite');
    tools.append(search, count);
    table.closest('.wp-block-table').before(tools);

    function filter() {
        const terms = search.value.toLowerCase().trim().split(/\s+/);
        let total = 0;
        for (const {row, text} of schools) {
            row.hidden = !terms.every(term => text.includes(term));
            if (!row.hidden) total++;
        }
        count.textContent = total ? `${total} school${total === 1 ? '' : 's'}` : 'No matching schools';
        table.hidden = !total;
    }
    search.value = new URL(window.location.href).searchParams.get('q') || '';
    filter();
    search.addEventListener('input', () => {
        filter();
        const url = new URL(window.location.href);
        if (search.value.trim()) url.searchParams.set('q', search.value.trim());
        else url.searchParams.delete('q');
        window.history.replaceState(window.history.state, '', url);
    });
}

initSchoolContacts();
document.addEventListener('apda:site-pjax-swapped', initSchoolContacts);
