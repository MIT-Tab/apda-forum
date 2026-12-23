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
        require $root . 'integrations/homepage/front.php';`});
    const main = new TextDecoder().decode(rendered.bytes).match(/<main id="apda-home">[\s\S]*?<\/main>/);
    if (!main) throw new Error('Homepage failed to render: ' + rendered.errors);
    const url = process.env.FORUM_URL + '/wp-content/plugins/asgaros-forum/';
    const browser = await chromium.launch();
    try {
        await testWordPressTheme(browser, url);
        const page = await browser.newPage({viewport: {width: 390, height: 844}});
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        await page.setContent(`<!doctype html><body class="apda-front">${main[0]}</body>`);
        for (const file of ['apda-home.css', 'apda-web/apda-web.css', 'apda-web/wordpress.css']) {
            await page.addStyleTag({url: url + 'skin/' + file});
        }
        const rows = page.locator('#events .event:visible');
        await expect(rows).toHaveCount(6);
        await expect(page.locator('#events a[href="https://example.org/invite"]')).toBeVisible();
        await expect(page.locator('#events a[href$="/123"]')).toBeVisible();
        await expect(page.locator('.recap li a')).toHaveCount(3);
        await expect(page.locator('.filters')).toBeHidden();

        await page.addScriptTag({url: url + 'js/apda-home.js'});
        await page.evaluate(() => document.fonts.ready);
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

        await choose('online');
        await expect(rows).toHaveCount(1);
        await expect(rows.locator('.date')).toHaveAttribute('rowspan', '1');
        await expect(rows.locator('.short')).toHaveText('Online, Open');
        await expect(rows.locator('.format')).toBeHidden();
        await choose('league');
        await expect(rows.first().locator('.date')).toHaveAttribute('rowspan', '2');
        await expect(page.getByText('APDA Meeting')).toBeHidden();
        await choose('past');
        await expect(rows).toHaveCount(1);
        await expect(rows.locator('.action a')).toHaveAttribute('href', /tournaments\/1267$/);
        await choose('all');
        await expect(rows.first().locator('.date')).toHaveAttribute('rowspan', '3');
        await page.getByText('More dates').click();
        await expect(rows).toHaveCount(8);
        await page.getByText('Show fewer').click();
        await expect(rows).toHaveCount(6);

        const speech = page.locator('.speeches button').nth(3);
        await speech.click();
        await expect(page.locator('#explain')).toContainText('Member of Opposition');
        await speech.click();
        await expect(page.locator('#explain')).toBeHidden();
        for (const width of [320, 390, 811, 1024, 1280]) {
            await page.setViewportSize({width, height: 844});
            await page.evaluate(() => document.documentElement.dataset.darkmode = 'dark');
            expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(width);
            await expect(rows.first()).toHaveCSS('display', 'table-row');
            await expect(rows.nth(1).locator('.format')).toBeVisible({visible: width > 980});
        }
        // The league changes dates at midnight Eastern, even in an open tab.
        await page.evaluate(() => document.body.insertAdjacentHTML('afterbegin', '<nav class="apda-unified-nav"></nav>'));
        const start = Date.parse('2026-12-23T00:00:00-05:00');
        const designs = ['bells', 'sleigh', 'wreath', 'boxing', 'henMedal', 'harmony', 'ringTree', 'pond', 'clock', 'year'];
        const pieces = page.locator('[data-season-piece]');
        await page.clock.install({time: new Date(start - 60000)});
        await page.clock.pauseAt(new Date(start - 1));
        await page.addScriptTag({url: url + 'js/apda-christmas-2026.js'});
        await expect(pieces).toHaveCount(0);
        for (const [day, design] of designs.entries()) {
            await page.clock.fastForward(day === 0 ? 1 : 86400000);
            await expect(pieces).toHaveCount(day + 1);
            const added = page.locator(`[data-addition="${day}"]`);
            await expect(added).toHaveAttribute('data-design', design);
            await expect(added).toHaveAttribute('aria-hidden', 'true');
            await expect(added).toHaveCSS('pointer-events', 'none');
        }
        await page.clock.fastForward(86400000);
        await expect(pieces).toHaveCount(0);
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
    await expect(page.locator('h2')).toHaveCSS('font-family', /Gelasio/);
    await expect(page.locator('#main')).toHaveCSS('background-color', 'rgb(255, 255, 255)');
    await expect(page.locator('.widget-title')).toHaveCSS('border-bottom-style', 'solid');
    await expect(page.locator('#content a')).toHaveCSS('color', 'rgb(31, 71, 153)');
    await page.evaluate(() => document.documentElement.dataset.darkmode = 'dark');
    await expect(page.locator('#main')).toHaveCSS('background-color', 'rgb(9, 9, 9)');
    await expect(page.locator('#colophon a')).toHaveCSS('color', 'rgb(169, 206, 255)');
    await page.close();
}
