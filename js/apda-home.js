(() => {
    const lists = document.querySelectorAll('#apda-home #events ul');
    if (lists.length < 2) return;

    const controls = document.querySelector('#apda-home .event-controls');
    const [previous, next] = controls.querySelectorAll('button');
    let current = 0;
    function show(index) {
        lists[current].hidden = true;
        current = index;
        lists[current].hidden = false;
        previous.disabled = current === 0;
        next.disabled = current === lists.length - 1;
    }
    previous.addEventListener('click', () => show(current - 1));
    next.addEventListener('click', () => show(current + 1));
    show(0);
    controls.hidden = false;
})();

// Two opposing contours send a line across the floor on alternating beats.
(() => {
    const canvas = document.querySelector('#apda-home canvas');
    const ctx = canvas?.getContext('2d');
    if (!ctx || !window.Path2D) return;
    const control = document.querySelector('#apda-home .motion-toggle');
    const reduce = matchMedia('(prefers-reduced-motion: reduce)');
    const profiles = [
        new Path2D("M-22 -60 C76 -65 163 -14 177 63 Q179 81 185 91 Q192 99 185 112 Q180 123 208 154 C217 164 213 169 191 172 Q185 174 188 184 Q197 194 180 198 Q175 201 190 205 Q192 210 184 215 Q176 218 181 237 C185 267 137 244 113 258 Q91 273 100 323 Q110 357 135 394"),
        new Path2D("M8 -48 C142 -45 157 33 168 84 Q168 92 176 101 Q180 107 176 112 Q171 120 195 151 Q211 165 182 168 Q177 172 185 182 Q194 190 172 194 Q164 195 183 200 Q191 204 180 212 Q173 216 179 232 Q184 262 136 250 Q67 234 84 349 L103 399")
    ];
    let paused = reduce.matches;
    let visible = true;
    let frame, last, elapsed = 0;

    function draw() {
        const w = canvas.clientWidth, h = canvas.clientHeight;
        const ratio = Math.min(devicePixelRatio, 2);
        if (!w || !h) return;
        if (canvas.width !== Math.round(w * ratio) || canvas.height !== Math.round(h * ratio)) {
            canvas.width = Math.round(w * ratio);
            canvas.height = Math.round(h * ratio);
        }
        ctx.setTransform(ratio, 0, 0, ratio, 0, 0);
        ctx.clearRect(0, 0, w, h);
        const dark = document.documentElement.dataset.darkmode === 'dark';
        const narrow = w <= 580;
        const mouth = w * (narrow ? .075 : .155);
        const baseline = h * (narrow ? .65 : .57);
        const phase = elapsed * Math.PI / 4000;
        const scale = h / 360;
        ctx.globalCompositeOperation = dark ? 'lighter' : 'source-over';

        profiles.forEach((profile, side) => {
            ctx.save();
            if (side) {
                ctx.translate(w, 0);
                ctx.scale(-1, 1);
            }
            const accent = side ? '#ee492c' : '#016ad0';
            const ink = dark ? (side ? '#fc9453' : '#418bff') : '#071d36';
            const spacing = Math.max(6, mouth / 55);
            const count = Math.ceil(mouth / spacing) + 4;
            for (let i = 0; i < count; i++) {
                const f = i / count;
                ctx.save();
                ctx.translate(mouth - i * spacing, baseline + f * 15 * Math.sin(phase + f * 6));
                ctx.scale(scale, scale * (1 + f * .5));
                ctx.translate(side ? -174 : -182, -198);
                ctx.strokeStyle = i ? ink : accent;
                ctx.globalAlpha = .95 * (1 - f) ** 1.3;
                ctx.lineWidth = (i ? 1.2 : 2) / scale;
                ctx.stroke(profile);
                ctx.restore();
            }

            // Keep the two endpoints fixed. A pulse travels from each speaker
            // in turn, fanning out in the space beneath the stationary links.
            const pulse = (phase / Math.PI + side + .5) % 2 - .5;
            const strands = narrow ? 8 : 14;
            for (let line = 0; line <= strands; line++) {
                const highlight = line === strands;
                const f = highlight ? .5 : line / strands;
                ctx.beginPath();
                for (let step = 0; step <= 128; step++) {
                    const u = step / 128;
                    const envelope = Math.sin(u * Math.PI) ** .72;
                    const ripple = Math.sin(10 * u - phase * 2 + f * 2 + side * 1.6)
                        * Math.cos(5 * u - f * 2 + phase) + .3 * Math.cos(23 * u - f * 3 - phase * 2);
                    const amplitude = .069 + .043 * Math.exp(-35 * (u - pulse) ** 2);
                    const depth = (narrow ? .195 : .277) + amplitude * ripple;
                    ctx.lineTo(mouth + (w - 2 * mouth) * u, baseline + h * envelope * depth);
                }
                ctx.strokeStyle = highlight ? accent : ink;
                ctx.lineWidth = highlight ? (narrow ? 2.2 : 3.5) : 1;
                ctx.globalAlpha = highlight ? 1 : (dark ? .48 : .63);
                ctx.stroke();
            }
            ctx.restore();
        });
    }

    function animate(now) {
        if (now - last >= 1000 / 30) {
            elapsed += now - last;
            last = now;
            draw();
        }
        frame = requestAnimationFrame(animate);
    }

    function sync() {
        cancelAnimationFrame(frame);
        control.classList.toggle('paused', paused);
        control.setAttribute('aria-label', paused ? 'Play animation' : 'Pause animation');
        if (visible && !document.hidden && !paused) {
            last = performance.now();
            frame = requestAnimationFrame(animate);
        }
    }

    control.hidden = false;
    control.addEventListener('click', () => { paused = !paused; sync(); });
    reduce.addEventListener('change', () => { paused = reduce.matches; sync(); });
    document.addEventListener('visibilitychange', sync);
    document.addEventListener('apda:themechange', draw);
    new ResizeObserver(draw).observe(canvas);
    new IntersectionObserver(([entry]) => {
        visible = entry.isIntersecting;
        sync();
    }).observe(canvas);
    draw();
    sync();
})();
