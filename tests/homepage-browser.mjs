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
            body: `<!doctype html><meta charset="utf-8"><body class="apda-front"><link rel="stylesheet" href="skin/apda-web/apda-web.css">
                <link rel="stylesheet" href="skin/apda-home.css"><link rel="stylesheet" href="skin/apda-web/wordpress.css">
                <main id="apda-home"><div class="paper">${html}</div></main><script src="js/apda-home.js"></script>`
        }));
        await testWordPressTheme(browser, url);
        await testDigest(browser, url);
        const time = new Date('2026-12-25T04:59:40Z');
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
                Array.from(document.querySelectorAll('.' + side + ' .point'), point =>
                    Array.from(point.querySelectorAll('.argument'), line => line.textContent).join(' ')).join('. '));
            const title = text + ' Government: ' + sides[0] + '. Opposition: ' + sides[1] + '.';
            if (title !== document.querySelector('#flow-title').textContent) throw new Error('Mismatched flow title: ' + text);
            for (const line of document.querySelectorAll('.motion, .argument')) {
                const {x, width} = line.getBBox();
                const left = line.closest('.opp') ? 315 : line.closest('.gov') ? 31 : 0;
                const right = line.closest('.gov') ? 255 : 540;
                if (x < left || x + width > right) throw new Error('Flow text out of bounds: ' + text);
            }
            return text;
        });
        const first = await readCase();
        await expect(page.locator('.flow button, .pen, .draft')).toHaveCount(0);
        await expect(hiddenLines).toHaveCount(4);
        for (const side of ['gov', 'opp']) {
            await expect(page.locator('.' + side + ' .point')).toHaveCount(2);
            await expect(page.locator('.' + side + ' .point:first-of-type .argument:visible')).toHaveCount(2);
        }
        // The first stroke writes the number, then the argument itself.
        const stroke = page.locator('#flow-ink path').nth(1);
        const offset = () => stroke.evaluate(path => parseFloat(path.style.strokeDashoffset));
        await page.clock.fastForward(750);
        const start = await offset();
        await page.clock.fastForward(250);
        expect(await offset()).toBeLessThan(start);
        await page.clock.fastForward(8900);
        await expect(notes.locator('[mask]')).toHaveCount(1);
        await page.clock.fastForward(200);
        await expect(notes.locator('[mask]')).toHaveCount(0);
        await expect(hiddenLines).toHaveCount(0);
        await page.clock.fastForward(9000);
        expect(await opacity()).toBe(1);
        await page.clock.fastForward(600);
        expect(await opacity()).toBeCloseTo(0.5, 1);
        await expect(motion).toHaveText(first);
        await page.clock.fastForward(400);
        await expect(hiddenLines).toHaveCount(4);
        await page.clock.fastForward(300);
        expect(await opacity()).toBeCloseTo(0.5, 1);
        await expect(motion).toHaveText(/gifts or coal/);
        await expect(page.locator('.lights')).toBeVisible();
        await readCase();

        await page.emulateMedia({reducedMotion: 'reduce'});
        await expect(notes.locator('[mask]')).toHaveCount(0);
        await expect(hiddenLines).toHaveCount(0);
        expect(await opacity()).toBe(1);
        await page.clock.fastForward(25000);
        await expect(motion).toHaveText(/gifts or coal/);
        await page.emulateMedia({reducedMotion: 'no-preference'});
        await expect(page.locator('.flow.running')).toBeVisible();

        // Simulate reading through the rest of the deck. The Christmas
        // interlude must not displace or repeat a standard case.
        const cases = new Set([first]);
        for (let i = 1; i < 100; i++) {
            await page.clock.fastForward(10050);
            await page.clock.fastForward(10000);
            cases.add(await readCase());
        }
        expect(cases.size).toBe(100);
        expect(errors).toEqual([]);
        console.log('Half-written flow, fade, Eastern midnight, reduced motion, case rotation and text bounds verified');
    } finally {
        await browser.close();
    }
}

// Test the shared theme with the markup hooks BlogHash supplies, without
// making the browser suite depend on a third-party theme download.
async function testWordPressTheme(browser, url) {
    const page = await browser.newPage({viewport: {width: 390, height: 844}});
    await page.setContent(`<!doctype html><body class="wp-theme-bloghash"><div id="page">
        <div id="main"><div class="bloghash-container">
            <main id="content"><article><h2>Heading</h2><a href="#">Link</a></article></main>
            <aside id="secondary"><div class="bloghash-widget"><div class="h4 widget-title">Title</div></div></aside>
        </div></div><footer id="colophon"><a href="#">Contact</a></footer></div></body>`);
    await page.addStyleTag({url: url + 'skin/apda-web/wordpress.css'});
    await expect(page.locator('h2')).toHaveCSS('font-family', /Gelasio/);
    await expect(page.locator('#main')).toHaveCSS('background-color', 'rgb(255, 255, 255)');
    await expect(page.locator('.widget-title')).toHaveCSS('border-bottom-style', 'solid');
    await expect(page.locator('#content a')).toHaveCSS('color', 'rgb(31, 71, 153)');
    await page.evaluate(() => document.documentElement.dataset.darkmode = 'dark');
    await expect(page.locator('#main')).toHaveCSS('background-color', 'rgb(9, 9, 9)');
    await expect(page.locator('#colophon a')).toHaveCSS('color', 'rgb(169, 206, 255)');
    await page.close();
}

// The branded Results embed includes a linked speaker list for each tournament.
async function testDigest(browser, url) {
    const page = await browser.newPage({viewport: {width: 390, height: 844}});
    const speaker = name => `<li><a class="apda-rr-speaker" href="/profiles/${name}">
        <span class="apda-rr-speaker-body"><span class="apda-rr-person">${name}</span></span></a></li>`;
    const group = names => `<div class="apda-rr-speakers-wrap">
        <ul class="apda-rr-speakers">${names.map(speaker).join('')}</ul></div>`;
    await page.setContent(`<body class="apda-front"><main id="apda-home"><div class="digest">
        <header><details class="calendar"><summary>Calendar</summary>
            <div class="calendar-links"><a href="#download">Download calendar</a></div>
        </details></header>
        <table id="events"><thead><tr><th>Date</th><th>Event</th><th>Format</th></tr></thead>
            <tbody><tr><td>Jan 8–9</td><th><a href="/tournament">University Open</a> <small><a href="/invite">Invite</a></small></th><td>Online</td></tr></tbody>
        </table>
        ${group(['Alex', 'Taylor', 'Jordan'])}${group(['Robin'])}
    </div></main></body>`);
    await page.addStyleTag({url: url + 'skin/apda-web/wordpress.css'});
    await page.addStyleTag({url: url + 'skin/apda-home.css'});
    await expect(page.locator('#events tbody tr')).toHaveCSS('display', 'table-row');
    await expect(page.locator('#events a[href="/invite"]')).toBeVisible();
    await expect(page.locator('#events a[href="/tournament"]')).toBeVisible();
    await expect(page.locator('.apda-rr-speaker:visible')).toHaveCount(4);
    await page.addScriptTag({url: url + 'js/apda-home.js'});

    const calendar = page.locator('.calendar summary');
    const download = page.getByText('Download calendar');
    await calendar.click();
    await download.focus();
    await page.keyboard.press('Escape');
    await expect(calendar).toBeFocused();
    await expect(download).toBeHidden();
    await calendar.click();
    await download.click();
    await expect(download).toBeHidden();

    const top = page.locator('.rankings summary');
    await expect(top).toContainText('Alex');
    await expect(page.getByText('Taylor')).toBeHidden();
    await expect(page.getByText('Robin')).toBeVisible();
    await calendar.click();
    await page.keyboard.press('Tab');
    await expect(download).toBeFocused();
    await page.keyboard.press('Tab');
    await expect(page.locator('#events a[href="/tournament"]')).toBeFocused();
    await page.keyboard.press('Tab');
    await expect(page.locator('#events a[href="/invite"]')).toBeFocused();
    await page.keyboard.press('Tab');
    await expect(top).toBeFocused();
    await expect(download).toBeHidden();
    await page.keyboard.press('Enter');
    await expect(page.getByText('Taylor')).toBeVisible();
    await expect(page.getByText('Jordan')).toBeVisible();
    await expect(page.locator('.rankings a[href="/profiles/Alex"]')).toBeVisible();
    await page.close();
}
