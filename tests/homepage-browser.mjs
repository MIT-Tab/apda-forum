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
        const pen = page.locator('.pen');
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
        const start = await pen.getAttribute('transform');
        await page.clock.fastForward(59000);
        await expect(pen).toBeVisible();
        expect(await pen.getAttribute('transform')).not.toEqual(start);
        await page.clock.fastForward(1100);
        await expect(pen).toBeHidden();
        await page.clock.fastForward(29800);
        await expect(motion).toHaveText(first);
        await page.clock.fastForward(200);
        await expect(motion).toHaveText(/gifts or coal/);
        await expect(page.locator('.lights')).toBeVisible();
        await readCase();

        await expect(page.locator('.flow button')).toHaveCount(0);
        await page.emulateMedia({reducedMotion: 'reduce'});
        await expect(pen).toBeHidden();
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
        console.log('Flow timing, Eastern midnight, reduced motion, case rotation and text bounds verified');
    } finally {
        await browser.close();
    }
}
