(() => {
    const root = document.getElementById('apda-calc');
    if (!root) return;

    const scale = JSON.parse(root.dataset.scale);
    const form = root.querySelector('form');
    const field = root.querySelector('#team-count');
    const schools = root.querySelector('#school-count');
    const error = root.querySelector('#count-error');
    const value = root.querySelector('#point-value');
    const next = root.querySelector('#calc-next');
    const brackets = root.querySelector('#calc-brackets');
    const steps = [...root.querySelectorAll('[data-step]')];

    // Match APDA Calc's pull-ups. Give the higher record the extra win
    // when a pair crosses brackets. An odd field has one winless bye slot.
    function projections(count) {
        const bye = count % 2;
        let previous = [count + bye];
        const rounds = [];
        for (let round = 1; round <= 5; round++) {
            const after = Array(round + 1).fill(0);
            let carry = 0;
            previous.forEach((teams, losses) => {
                const winners = Math.ceil((teams - carry) / 2);
                after[losses] += winners;
                after[losses + 1] += teams - winners;
                carry = (teams + carry) % 2;
            });
            previous = after;
            const visible = after.slice();
            visible[round] -= bye;
            rounds.unshift(visible);
        }
        return rounds;
    }

    function updateBrackets(count) {
        const columns = projections(count);
        const body = document.createElement('tbody');
        for (let losses = 0; losses <= columns.length; losses++) {
            const row = body.insertRow();
            columns.forEach(column => {
                const cell = row.insertCell();
                if (losses >= column.length) return;
                const wins = column.length - losses - 1;
                const record = document.createElement('span');
                record.textContent = wins + '–' + losses;
                const total = document.createElement('b');
                total.textContent = column[losses];
                cell.append(record, ' ', total);
            });
        }
        brackets.querySelector('tbody').replaceWith(body);
    }

    function saveAddress(count, four) {
        const url = new URL(location.href);
        url.searchParams.delete('teamCount');
        url.searchParams.set('teams', count);
        if (four) url.searchParams.set('schools', '4');
        else url.searchParams.delete('schools');
        try {
            history.replaceState(history.state, '', url);
        } catch {
            // Some in-app browsers throttle URL updates. Calculation is local.
        }
    }

    function render(save = true) {
        const count = /^[0-9]{1,4}$/.test(field.value) ? Number(field.value) : 0;
        const four = schools.checked;
        field.setAttribute('aria-invalid', String(!count));
        error.hidden = !!count;
        steps[0].disabled = count <= 1;
        steps[1].disabled = !count || count >= 9999;
        value.parentElement.hidden = next.hidden = !count;
        brackets.hidden = !count;
        root.querySelector('.calc-tables').hidden = count < 8;
        if (!count) {
            for (const row of root.querySelectorAll('[data-points] tbody tr')) row.hidden = true;
            return;
        }

        const limit = four ? Math.min(count, 8) : count;
        const band = scale.filter(b => b.minimum <= limit).pop();
        const upcoming = scale.find(b => b.minimum > limit);
        value.textContent = band.team[0];
        if (count < 8) next.textContent = 'Fewer than 8 teams earn no points.';
        else if (four) next.textContent = 'Four schools cap the value at 8 points.';
        else if (upcoming) next.textContent = upcoming.team[0] + ' points at ' + upcoming.minimum + ' teams';
        else next.textContent = 'Maximum value at 80 or more teams.';

        for (const table of root.querySelectorAll('[data-points]')) {
            const points = band[table.dataset.points];
            [...table.tBodies[0].rows].forEach((row, i) => {
                row.hidden = !points[i];
                row.cells[1].textContent = points[i];
            });
        }
        updateBrackets(count);
        if (save) saveAddress(count, four);
    }

    steps.forEach(button => {
        button.hidden = false;
        button.addEventListener('click', () => {
            field.value = Number(field.value) + Number(button.dataset.step);
            render();
        });
    });
    form.querySelector('.calc-submit').hidden = true;
    form.noValidate = true;
    form.addEventListener('submit', event => {
        event.preventDefault();
        render();
        if (!error.hidden) field.focus();
        else field.blur();
    });
    field.addEventListener('input', () => render());
    field.addEventListener('keydown', e => {
        if (!['ArrowUp', 'ArrowDown'].includes(e.key)) return;
        e.preventDefault();
        steps[e.key === 'ArrowUp' ? 1 : 0].click();
    });
    schools.addEventListener('change', () => render());
    render(false);
})();
