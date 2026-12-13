// Keep the season download and the tournament-specific links in one disclosure.
(() => {
    const calendar = document.querySelector('#apda-home .calendar');
    if (!calendar) return;
    document.addEventListener('click', event => {
        if (!calendar.contains(event.target) || event.target.closest('a')) calendar.open = false;
    });
    document.addEventListener('focusin', event => {
        if (!calendar.contains(event.target)) calendar.open = false;
    });
    calendar.addEventListener('keydown', event => {
        if (event.key === 'Escape' && calendar.open) {
            calendar.open = false;
            calendar.querySelector('summary').focus();
        }
    });
})();

// Enhance each native Results widget independently. Leave a complete list in
// place without JavaScript, for an unfamiliar feed layout, or for a single speaker.
document.querySelectorAll('#apda-home .apda-rr-speakers-wrap').forEach(group => {
    const list = group.querySelector('.apda-rr-speakers');
    if (!list || list.children.length < 2) return;
    const first = list.firstElementChild;
    const speaker = first.querySelector('.apda-rr-speaker-body');
    const name = speaker?.querySelector('.apda-rr-person')?.textContent.trim();
    const profile = first.querySelector('a.apda-rr-speaker');
    if (!name || !profile) return;

    const details = document.createElement('details');
    details.className = 'rankings';
    const summary = document.createElement('summary');
    const label = document.createElement('span');
    label.textContent = 'Top speaker';
    summary.append(label, speaker);
    profile.className = 'profile';
    profile.textContent = 'View ' + name + '’s profile';
    first.remove();
    details.append(summary, list, profile);
    group.replaceChildren(details);
});

// Start with the first argument on each side. Write the second pair
// in debate order. Without JavaScript the whole sheet stays readable.
(() => {
    const flow = document.querySelector('#apda-home .flow');
    if (!flow) return;
    const {cases, specials} = JSON.parse(flow.querySelector('#flow-data').textContent);
    const sheet = flow.querySelector('.sheet');
    const lines = sheet.querySelectorAll('.motion, .argument');
    const ink = sheet.querySelector('#flow-ink');
    const notes = sheet.querySelector('.notes');
    const reduce = matchMedia('(prefers-reduced-motion: reduce)');
    const writing = 10000, hold = 10000, fade = 600;
    const cycle = writing + hold;
    const strokesToWrite = Array.from(notes.querySelectorAll('.point + .point text'));
    // Keep the opening state visible while the handwriting font loads.
    if (!reduce.matches) strokesToWrite.forEach(node => node.style.visibility = 'hidden');

    // Stroke paths in hundredths of an em relative to each handwritten glyph's
    // baseline. The font still supplies the actual ink outlines and spacing.
    const strokes = {
        a:'M40,-28Q28,-50 13,-13T40,-28Q36,-11 47,-7',
        b:'M34,-63Q23,-42 15,-12Q43,-48 45,-28T22,-5',
        c:'M34,-26Q37,-51 17,-28T11,-5Q24,0 36,-14',
        d:'M37,-27Q19,-40 12,-17T38,-28M50,-62Q33,-23 37,-2',
        e:'M14,-23C51,-9 35,-52 18,-31S11,8 32,-9',
        f:'M44,-52C53,-75 20,-67 11,7M15,-28L34,-32',
        g:'M38,-26Q28,-48 17,-25T36,-29Q27,40 9,6',
        h:'M30,-62L13,-8Q48,-52 41,-6L48,-5',
        i:'M20,-29L12,-5M24,-46L28,-51',
        j:'M20,-33Q8,37 -6,12M23,-50L29,-55',
        k:'M34,-63L11,-5M39,-32L19,-21Q34,1 41,-4',
        l:'M31,-62Q12,-22 12,-3',
        m:'M20,-35L12,-7Q44,-45 33,-8Q57,-42 56,-6L61,-5',
        n:'M22,-33L12,-8Q48,-45 41,-7L45,-6',
        o:'M35,-34C19,-34 4,4 26,-6S43,-38 32,-34',
        p:'M23,-39Q9,0 6,18M17,-16C35,-47 55,-12 18,-7',
        q:'M39,-34C12,-36 -6,10 36,-27Q22,7 25,19',
        r:'M23,-36L13,-6Q20,-27 43,-32',
        s:'M37,-28Q38,-47 16,-29T28,-8Q22,0 13,-3',
        t:'M32,-52Q-3,13 34,-9M15,-38L38,-39',
        u:'M22,-33Q0,23 38,-29Q31,-9 37,-3',
        v:'M14,-32L20,-8L39,-31',
        w:'M19,-34Q10,18 36,-32Q27,18 56,-29',
        x:'M18,-32Q26,-11 39,-4M38,-32L10,-6',
        y:'M17,-35Q15,8 36,-31Q12,32 -3,14',
        z:'M13,-33L38,-31L7,-6L39,-7',
        A:'M7,1Q46,-83 51,-61L48,-1M18,-25L48,-30',
        B:'M35,-62L12,-4M31,-61C63,-74 62,-39 21,-30C70,-43 55,20 17,0',
        C:'M48,-43C76,-88 11,-61 16,-6Q19,12 47,-8',
        D:'M34,-63L14,2M24,-67C93,-69 56,26 10,1',
        E:'M61,-63L28,-57Q-9,23 52,-10M22,-28L51,-36',
        F:'M36,-62L11,0M22,-58L62,-62M18,-32L49,-33',
        G:'M56,-57C30,-83 -3,9 26,3Q54,-6 49,-29L35,-30',
        H:'M36,-66L11,4M70,-62L48,1M21,-32L57,-32',
        I:'M22,-55L58,-61M43,-61L22,-1M7,0L41,-2',
        J:'M25,-63L42,-65Q13,33 -2,15',
        K:'M35,-63L11,1M65,-60L25,-30Q35,-2 48,1',
        L:'M37,-65Q-15,21 43,-3',
        M:'M5,2L42,-59Q22,44 73,-60L66,1',
        N:'M11,4Q43,-102 41,-34T72,-70',
        O:'M46,-61C12,-62 2,23 33,-2S65,-67 43,-61',
        P:'M33,-62L11,2M30,-63C67,-69 64,-22 21,-24',
        Q:'M46,-61C12,-62 2,23 33,-2S65,-67 43,-61M29,-13L44,8',
        R:'M39,-62L12,1M32,-61C62,-75 82,-42 24,-24L53,4',
        S:'M55,-48C86,-87 -20,-48 34,-20Q59,3 16,1',
        T:'M20,-57L62,-61M41,-60L22,1',
        U:'M33,-64Q-5,42 46,-11L63,-63',
        V:'M28,-65Q19,38 44,-20L64,-64',
        W:'M28,-60Q0,50 58,-59Q32,55 86,-60',
        X:'M30,-62Q38,-1 51,-1M63,-61L9,2',
        Y:'M27,-64Q25,0 65,-62M37,-30L25,3',
        Z:'M28,-63Q89,-72 24,-14L10,2L48,-1',
        0:'M46,-49C16,-58 6,11 32,-7Q52,-15 48,-50',
        1:'M20,-33L48,-53L32,-2',
        2:'M23,-45Q70,-61 16,-6L48,-10',
        4:'M35,-53Q0,-10 39,-27M50,-50L33,-3',
        6:'M47,-50Q20,-45 16,-10C19,9 70,-43 20,-30',
        '?':'M26,-55C25,-78 70,-78 40,-38L25,-22M17,-4L23,-6',
        '!':'M36,-69L18,-19M10,-4L16,-6',
        ',':'M14,-9L5,6', '.':'M11,-9L17,-10', '…':'M11,-9L56,-10',
        '’':'M26,-64L20,-47', ':':'M21,-31L23,-31M13,-9L16,-9',
        '/':'M47,-70L6,8', '-':'M7,-24L35,-26'
    };

    function trace(text) {
        const scale = parseFloat(getComputedStyle(text).fontSize) / 100;
        const route = Array.from(text.textContent, (char, i) => {
            if (char === ' ') return '';
            const {x, y} = text.getStartPositionOfChar(i);
            const glyph = strokes[char] || 'M5,-30L45,-12';
            return glyph.replace(/(-?\d+),(-?\d+)/g, (_, dx, dy) =>
                (x + dx * scale).toFixed(1) + ',' + (y + dy * scale).toFixed(1));
        }).join('');
        // Dash patterns restart at each SVG moveto. Join the routes across
        // the paper so each dash reveals one line in reading order.
        return route.replace(/(?!^)M/g, 'L');
    }

    let tracks, distance, elapsed = 0;
    let timer, frame, lastTime, visible = false, fadingIn = false;
    let deck = [], current;

    function prepareInk() {
        ink.replaceChildren();
        distance = 0;
        tracks = strokesToWrite.map(node => {
            const path = document.createElementNS(sheet.namespaceURI, 'path');
            path.setAttribute('d', trace(node));
            path.setAttribute('fill', 'none');
            path.setAttribute('stroke', 'white');
            path.setAttribute('stroke-width', '14');
            path.setAttribute('stroke-linecap', 'round');
            ink.append(path);
            const length = path.getTotalLength();
            const start = distance;
            distance += length;
            path.style.strokeDasharray = length;
            path.style.strokeDashoffset = length;
            node.style.visibility = 'hidden';
            return {node, path, start, length};
        });
        draw();
    }

    function draw() {
        const position = elapsed / writing * distance;
        for (const track of tracks) {
            const {node, path, start, length} = track;
            if (track.done) continue;
            if (position <= start) break;
            node.style.visibility = '';
            if (position >= start + length) {
                node.removeAttribute('mask');
                track.done = true;
                continue;
            }
            node.setAttribute('mask', 'url(#flow-ink)');
            path.style.strokeDashoffset = length - (position - start);
            break;
        }
    }

    function finish() {
        for (const node of strokesToWrite) {
            node.removeAttribute('mask');
            node.style.visibility = '';
        }
        tracks = null;
    }

    // Give everyone the same holiday opener in league time, even on a cached
    // homepage. Deal every ordinary motion once before reshuffling.
    const calendar = new Intl.DateTimeFormat('en-US', {
        timeZone: 'America/New_York', month: '2-digit', day: '2-digit'
    });
    let day;
    function nextCase() {
        const date = calendar.format(new Date()).replace('/', '-');
        if (date !== day) {
            day = date;
            const [theme, special] = specials[day] || [];
            decorate(theme);
            if (special) return special;
        }
        if (!deck.length) {
            deck = cases.slice();
            for (let i = deck.length - 1; i > 0; i--) {
                const j = Math.floor(Math.random() * (i + 1));
                [deck[i], deck[j]] = [deck[j], deck[i]];
            }
            if (deck.at(-1) === current) deck.unshift(deck.pop());
        }
        return deck.pop();
    }

    const describe = side => side.map(point => point.join(' ')).join('. ');

    function showCase(transition = false) {
        current = nextCase();
        const [question, gov, opp] = current;
        sheet.querySelector('title').textContent = `${question} Government: ${describe(gov)}. Opposition: ${describe(opp)}.`;
        const words = current.flat(2);
        lines.forEach((line, i) => {
            line.textContent = words[i];
            // Vary the slant slightly along the ruled line without moving
            // the baseline or changing the stroke path on each frame.
            const angles = Array.from(words[i], (char, j) => Math.round(1.2 * Math.sin(j * 1.7 + i)));
            line.setAttribute('rotate', angles.join(' '));
            line.style.fontSize = '';
        });
        // Use the same size for both sides, leaving room for the numbers.
        const widths = Array.from(lines, line => line.getComputedTextLength());
        const argumentScale = 209 / Math.max(...widths.slice(1));
        lines.forEach((line, i) => {
            const ratio = i === 0 ? 515 / widths[0] : argumentScale;
            if (ratio < 1) line.style.fontSize = parseFloat(getComputedStyle(line).fontSize) * ratio + 'px';
        });
        elapsed = 0;
        lastTime = undefined;
        fadingIn = transition;
        if (!reduce.matches) prepareInk();
        sync();
    }

    // Fade only the ink between cases. The paper stays
    // in place. Sleep through the still part of the hold between cases.
    function render() {
        if (elapsed >= cycle) return showCase(true);
        if (elapsed < writing) draw();
        else if (tracks) finish();
        const left = cycle - elapsed;
        notes.style.opacity = Math.min(1, left / fade, fadingIn ? elapsed / fade : 1);
        if (elapsed >= writing && left > fade) {
            timer = setTimeout(sync, left - fade);
        } else {
            frame = requestAnimationFrame(tick);
        }
    }

    function tick(now) {
        if (now - lastTime < 1000 / 30) {
            frame = requestAnimationFrame(tick);
            return;
        }
        elapsed += now - lastTime;
        lastTime = now;
        render();
    }

    function sync() {
        cancelAnimationFrame(frame);
        clearTimeout(timer);
        const now = performance.now();
        if (lastTime !== undefined) elapsed += now - lastTime;
        lastTime = undefined;
        const running = visible && !document.hidden && !reduce.matches;
        flow.classList.toggle('running', running);
        if (reduce.matches) {
            finish();
            notes.style.opacity = '';
        } else if (running) {
            lastTime = now;
            render();
        }
    }

    function decorate(theme) {
        flow.dataset.edition = theme || '';
        const marks = flow.querySelector('.margin-marks');
        const symbols = {christmas: '❄', stars: '✧', hearts: '♡', leaves: '❧', pi: 'π', bats: '☾'};
        marks.replaceChildren();
        if (!theme) return;
        for (let i = 0; i < 8; i++) {
            const mark = document.createElement('span');
            mark.textContent = symbols[theme];
            mark.style.setProperty('--i', i);
            marks.append(mark);
        }
    }

    document.fonts.ready.then(() => {
        reduce.addEventListener('change', () => {
            if (!reduce.matches && elapsed < writing) prepareInk();
            sync();
        });
        document.addEventListener('visibilitychange', sync);
        new IntersectionObserver(([entry]) => {
            visible = entry.isIntersecting;
            sync();
        }).observe(flow);
        showCase();
    });
})();
