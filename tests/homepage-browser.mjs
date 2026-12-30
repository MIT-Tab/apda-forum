import { chromium, expect } from '@playwright/test';

// Render the actual PHP template in Playground with a fixed calendar. Only the
// homepage markup and plugin assets go to the browser, no remote APDA assets.
export async function testHomepage(playground) {
    const rendered = await playground.run({code: `<?php
        require '/wordpress/wp-load.php';
        $root = WP_PLUGIN_DIR . '/asgaros-forum/';
        require_once $root . 'scripts/deploy/apda-brand.php';
        $fields = ['format' => '', 'invite' => '', 'tournament' => ''];
        $past = ['start' => '20200101', 'end' => '20200102'];
        $weekend = ['start' => '20990108', 'end' => '20990110'];
        $events = [
            ['name' => 'Columbia', 'tournament' => 'https://results.apda.online/core/tournaments/1267'] + $past + $fields,
            ['name' => 'In person'] + $weekend + $fields,
            ['name' => 'Online Open', 'format' => 'Online, Open', 'tournament' => 'https://results.apda.online/core/tournaments/123', 'invite' => 'https://example.org/invite'] + $weekend + $fields,
            ['name' => 'APDA Meeting'] + $weekend + $fields,
        ];
        foreach ([11,12,13,14,15] as $day) {
            $events[] = ['name' => 'Host ' . $day, 'start' => '209902' . $day, 'end' => '209902' . ($day+1)] + $fields;
        }
        set_transient('apda_home_calendar_v2', $events, 120);
        set_transient('apda_recent_results_embed_v2', require $root . 'tests/homepage-fixture.php', 120);
        require $root . 'integrations/homepage/front.php';
        require $root . 'integrations/homepage/speeches.php';`});
    const html = new TextDecoder().decode(rendered.bytes);
    const home = html.match(/<main id="apda-home">[\s\S]*?<\/footer>/);
    const guide = html.match(/<section id="speaking-times"[\s\S]*?<\/section>/);
    if (!home || !guide) throw new Error('Homepage failed to render: ' + rendered.errors);
    const url = process.env.FORUM_URL + '/wp-content/plugins/asgaros-forum/';
    const browser = await chromium.launch();
    try {
        await testWordPressTheme(browser, url);
        const page = await browser.newPage({viewport: {width: 390, height: 844}});
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        await page.setContent(`<!doctype html><body class="apda-front">${home[0]}</body>`);
        for (const file of ['apda-home.css', 'apda-web/apda-web.css', 'apda-web/wordpress.css']) {
            await page.addStyleTag({url: url + 'skin/' + file});
        }
        const rows = page.locator('#events .event:visible');
        await expect(rows).toHaveCount(6);
        const open = rows.nth(1).locator('summary');
        await open.click(); // Event links still work before loading the script.
        await expect(page.locator('#events a[href="https://example.org/invite"]')).toBeVisible();
        await expect(page.locator('#events a[href$="/123"]')).toBeVisible();
        await open.click();
        await expect(page.locator('.recap li a')).toHaveCount(3);
        await expect(page.locator('.three-posts img')).toHaveCount(3);
        await expect(page.locator('#speaking-times')).toHaveCount(0);
        await expect(page.locator('.filters')).toBeHidden();

        await page.addScriptTag({url: url + 'js/apda-home.js'});
        await page.evaluate(() => document.fonts.ready);
        const footer = page.locator('.home-footer');
        const main = await page.locator('#apda-home').boundingBox();
        expect((await footer.boundingBox()).y).toBeGreaterThanOrEqual(main.y + main.height);
        await page.setViewportSize({width: 1920, height: 1440});
        const bar = await footer.boundingBox();
        expect(Math.round(bar.y + bar.height)).toBe(1440);
        await page.setViewportSize({width: 390, height: 844});
        const filter = page.locator('.filters summary');
        const choose = async value => {
            await filter.click();
            await page.locator('[data-filter="' + value + '"]').click();
            await expect(filter).toBeFocused();
            await expect(page.locator('.filters div')).toBeHidden();
        };
        await filter.click();
        await page.keyboard.press('Tab');
        await page.keyboard.press('Escape');
        await expect(filter).toBeFocused();
        await expect(page.locator('.filters div')).toBeHidden();

        await filter.press('ArrowDown');
        await expect(page.locator('[data-filter="all"]')).toBeFocused();
        await page.keyboard.press('ArrowUp');
        await expect(page.locator('[data-filter="past"]')).toBeFocused();
        await page.keyboard.press('Escape');
        await expect(filter).toBeFocused();
        await choose('online');
        await expect(rows).toHaveCount(1);
        await expect(rows.locator('time')).toHaveAttribute('datetime', '2099-01-08');
        await expect(rows.locator('.event-info')).toHaveText('Online, open');
        await rows.locator('summary').click();
        await rows.locator('.choices a').first().focus();
        await page.keyboard.press('Escape');
        await expect(rows.locator('summary')).toBeFocused();
        await expect(rows.locator('.choices')).toBeHidden();
        await choose('league');
        await expect(page.locator('#events ul:visible').first().locator('.event:visible')).toHaveCount(2);
        await expect(page.getByText('APDA Meeting')).toBeHidden();
        await choose('past');
        await expect(rows).toHaveCount(1);
        await rows.locator('summary').click();
        await expect(rows.locator('.choices a')).toHaveAttribute('href', /tournaments\/1267$/);
        await choose('all');
        await expect(page.locator('#events ul:visible').first().locator('.event:visible')).toHaveCount(3);
        await page.getByText('More dates').click();
        await expect(rows).toHaveCount(8);
        await page.getByText('Show fewer').click();
        await expect(rows).toHaveCount(6);

        for (const width of [320, 390, 640, 811, 1024, 1280]) {
            await page.setViewportSize({width, height: 844});
            await page.evaluate(() => document.documentElement.dataset.darkmode = 'dark');
            expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
            await expect(rows.first().locator('time')).toBeVisible();
            await expect(rows.nth(1).locator('.event-info')).toBeVisible();
            const photos = await page.locator('.story-link img').evaluateAll(async images => {
                await Promise.all(images.map(img => img.decode()));
                return images.map(img => [img.clientWidth, img.clientHeight]);
            });
            expect(photos[0][0]).toBeGreaterThan(80);
            for (const [w, h] of photos) {
                expect(Math.abs(w - photos[0][0])).toBeLessThanOrEqual(1);
                expect(Math.abs(h - photos[0][1])).toBeLessThanOrEqual(1);
            }
        }
        await page.setContent(`<!doctype html><body class="wp-theme-bloghash"><div id="page"><main id="main">${guide[0]}</main></div></body>`);
        await page.addStyleTag({url: url + 'skin/apda-web/apda-web.css'});
        await page.addStyleTag({url: url + 'skin/apda-web/wordpress.css'});
        await page.addStyleTag({url: url + 'skin/apda-speeches.css'});
        await page.addScriptTag({url: url + 'js/apda-speeches.js'});
        await page.setViewportSize({width: 320, height: 640});
        const speeches = page.locator('#speaking-times button');
        await expect(speeches).toHaveCount(6);
        await speeches.nth(3).click();
        await expect(page.locator('#speech-description')).toContainText('Member of Opposition');
        await speeches.nth(4).press('Enter');
        await expect(speeches.nth(3)).toHaveAttribute('aria-expanded', 'false');
        await expect(page.locator('#speech-description')).toContainText('Leader of Opposition Rebuttal');
        await speeches.nth(4).click();
        await expect(page.locator('#speech-description')).toBeHidden();
        expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(320);
        expect(errors).toEqual([]);
        console.log('Homepage schedule, filters, results, and speech details verified');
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
    await expect(page.locator('h2')).toHaveCSS('font-family', /Roboto Slab/);
    await expect(page.locator('#main')).toHaveCSS('background-color', 'rgb(255, 255, 255)');
    await expect(page.locator('.widget-title')).toHaveCSS('border-bottom-style', 'solid');
    await expect(page.locator('#content a')).toHaveCSS('color', 'rgb(57, 107, 148)');
    await page.evaluate(() => document.documentElement.dataset.darkmode = 'dark');
    await expect(page.locator('#main')).toHaveCSS('background-color', 'rgb(9, 9, 9)');
    await expect(page.locator('#colophon a')).toHaveCSS('color', 'rgb(150, 203, 255)');
    await page.close();
}
