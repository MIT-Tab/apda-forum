import { chromium, expect } from '@playwright/test';

// Exercise the real PHP partial and plugin assets without installing the
// APDA-specific header plugin or putting a test route on a WordPress site.
export async function testFlows(playground) {
    const partial = await playground.run({code: `<?php
        require '/wordpress/wp-load.php';
        require WP_PLUGIN_DIR . '/asgaros-forum/integrations/homepage/flow.php';`});
    const html = new TextDecoder().decode(partial.bytes);
    const browser = await chromium.launch();
    try {
        const page = await browser.newPage({viewport: {width: 390, height: 844}});
        const errors = [];
        page.on('pageerror', e => errors.push(e.message));
        const url = process.env.FORUM_URL + '/wp-content/plugins/asgaros-forum/';
        await page.route(url, route => route.fulfill({
            contentType: 'text/html',
            body: `<!doctype html><meta charset="utf-8"><link rel="stylesheet" href="skin/apda-home.css">
                <main id="apda-home"><div class="paper">${html}</div></main><script src="js/apda-home.js"></script>`
        }));
        const time = new Date('2026-12-25T04:58:50Z');
        await page.clock.install({time});
        await page.clock.pauseAt(new Date(+time + 5000));
        await page.goto(url);
        await expect(page.locator('.flow.running')).toBeVisible();
        const motion = page.locator('.motion');
        const notes = page.locator('.notes');
        const hiddenLines = page.locator('.argument:not(:visible)');
        const opacity = () => notes.evaluate(node => Number(getComputedStyle(node).opacity));
        const readCase = () => page.evaluate(() => {
            const text = document.querySelector('.motion').textContent;
            const sides = ['gov', 'opp'].map(side =>
                Array.from(document.querySelectorAll('.' + side + ' .argument'), line => line.textContent).join(' '));
            const title = text + ' Government: ' + sides[0] + '. Opposition: ' + sides[1] + '.';
            if (title !== document.querySelector('#flow-title').textContent) throw new Error('Mismatched flow title: ' + text);
            for (const line of document.querySelectorAll('.motion, .argument')) {
                const {x, width} = line.getBBox();
                const left = line.closest('.opp') ? 302 : 0;
                const right = line.closest('.gov') ? 236 : 540;
                if (x < left || x + width > right) throw new Error('Flow text out of bounds: ' + text);
            }
            return text;
        });
        const first = await readCase();
        await expect(page.locator('.flow button, .pen, .draft')).toHaveCount(0);
        await expect(hiddenLines).toHaveCount(4);
        await expect(page.locator('.gov .argument').first()).toBeVisible();
        await expect(page.locator('.opp .argument').first()).toBeVisible();
        await page.clock.fastForward(1000);
        const stroke = page.locator('#flow-ink path').first();
        const offset = () => stroke.evaluate(path => parseFloat(path.style.strokeDashoffset));
        const start = await offset();
        await page.clock.fastForward(1000);
        expect(await offset()).toBeLessThan(start);
        await page.clock.fastForward(57000);
        await expect(notes.locator('[mask]')).toHaveCount(1);
        await page.clock.fastForward(1100);
        await expect(notes.locator('[mask]')).toHaveCount(0);
        await expect(hiddenLines).toHaveCount(0);
        await page.clock.fastForward(28500);
        expect(await opacity()).toBe(1);
        await page.clock.fastForward(1000);
        expect(await opacity()).toBeCloseTo(0.5, 1);
        await expect(motion).toHaveText(first);
        await page.clock.fastForward(500);
        await expect(hiddenLines).toHaveCount(4);
        await page.clock.fastForward(400);
        expect(await opacity()).toBeCloseTo(0.5, 1);
        await expect(motion).toHaveText(/gifts or coal/);
        await expect(page.locator('.lights')).toBeVisible();
        await readCase();

        await page.emulateMedia({reducedMotion: 'reduce'});
        await expect(notes.locator('[mask]')).toHaveCount(0);
        await expect(hiddenLines).toHaveCount(0);
        expect(await opacity()).toBe(1);
        await page.clock.fastForward(95000);
        await expect(motion).toHaveText(/gifts or coal/);
        await page.emulateMedia({reducedMotion: 'no-preference'});
        await expect(page.locator('.flow.running')).toBeVisible();

        // Simulate reading through the rest of the deck. The Christmas
        // interlude must not displace or repeat a standard case.
        const cases = new Set([first]);
        for (let i = 1; i < 100; i++) {
            await page.clock.fastForward(60050);
            await page.clock.fastForward(30000);
            cases.add(await readCase());
        }
        expect(cases.size).toBe(100);
        expect(errors).toEqual([]);
        console.log('Half-written flow, fade, Eastern midnight, reduced motion, case rotation and text bounds verified');
    } finally {
        await browser.close();
    }
}
