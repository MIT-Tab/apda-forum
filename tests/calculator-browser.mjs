import { chromium, expect } from '@playwright/test';

// Run after the login test has installed the league's MU header and drawer.
export async function testCalculator() {
    const base = process.env.FORUM_URL;
    const url = base + '/point-calculator/';
    const browser = await chromium.launch();
    try {
        const page = await browser.newPage({viewport: {width: 390, height: 844}});
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        await page.route('**/*', route => route.request().url().startsWith(base) ? route.continue() : route.abort());
        const response = await page.goto(url);
        expect(response.status()).toBe(200);
        await expect(page.locator('.apda-unified-nav')).toHaveCount(1);
        await expect(page.locator('#point-value')).toHaveText('18');
        // Match the deployed site's table overrides when running in Playground.
        const backdrop = await page.addStyleTag({content: `
            html[data-darkmode="dark"] table tbody tr:nth-child(odd) { background-color: #19212c !important; }
            html[data-darkmode="dark"] table tbody tr:nth-child(even) { background-color: #202b38 !important; }
        `});
        const teamRows = page.locator('.calc-tables table').first().locator('tbody tr');
        await page.evaluate(() => document.documentElement.dataset.darkmode = 'dark');
        await expect(teamRows.nth(0)).toHaveCSS('background-color', 'rgb(38, 38, 38)');
        await expect(teamRows.nth(1)).toHaveCSS('background-color', 'rgb(25, 25, 25)');
        await page.evaluate(() => document.documentElement.dataset.darkmode = 'light');
        await backdrop.evaluate(node => node.remove());
        const input = page.locator('#team-count');
        const rows = type => page.locator('[data-points=' + type + '] tbody tr:visible td');
        const last = page.locator('#calc-brackets tbody td:first-child b');
        await expect(last).toHaveText(['2', '10', '20', '20', '10', '2']);
        for (const width of [320, 390, 768, 1280]) {
            await page.setViewportSize({width, height: 844});
            const layout = await page.evaluate(async () => {
                await document.fonts.ready;
                const top = [...document.querySelectorAll('[data-points] thead')].map(el => el.getBoundingClientRect().top);
                return [document.documentElement.scrollWidth <= innerWidth, Math.abs(top[0] - top[1]) < 1];
            });
            expect(layout).toEqual([true, true]);
        }
        await input.fill('63');
        await expect(last).toHaveText(['2', '10', '20', '20', '10', '1']);
        await expect(rows('team')).toHaveText(['17', '13', '6.75', '2.5']);
        await page.getByRole('button', {name: 'One more team'}).press('Enter');
        await expect(rows('team')).toHaveText(['18', '14', '7.5', '3']);
        await input.fill('72');
        await expect(rows('team')).toHaveText(['19', '15', '8.25', '3.5', '0.75']);
        await expect(rows('speaker')).toHaveText(['19', '16.5', '14', '11.5', '9', '6.5', '4', '1.5']);
        await page.getByRole('checkbox', {name: 'Only four schools competed'}).check();
        await expect(rows('team')).toHaveText(['8', '4']);
        await expect(rows('speaker')).toHaveText(['8', '5.5', '3', '0.5']);
        expect(new URL(page.url()).searchParams.get('teams')).toBe('72');
        await page.reload();
        await expect(input).toHaveValue('72');
        await expect(page.locator('#school-count')).toBeChecked();
        await page.locator('#school-count').uncheck();
        expect(new URL(page.url()).searchParams.has('schools')).toBeFalsy();
        for (const invalid of ['', '0', '-1', '15.5', '2e2', '99999']) {
            await input.fill(invalid);
            await expect(page.locator('#count-error')).toBeVisible();
            await expect(page.locator('.calc-tables')).toBeHidden();
            await expect(page.locator('#calc-brackets')).toBeHidden();
        }
        await input.fill('7');
        await expect(page.locator('#point-value')).toHaveText('0');
        await expect(page.locator('.calc-tables')).toBeHidden();
        await input.fill('80');
        await expect(page.locator('#count-error')).toBeHidden();
        await expect(rows('team')).toHaveText(['20', '16', '9', '4', '1.5']);
        await expect(rows('speaker')).toHaveCount(8);
        await page.goto(base + '/calc/?teamCount=17');
        await expect(input).toHaveValue('17');
        await expect(last).toHaveText(['1', '3', '5', '5', '3', '0']);
        await expect(page.locator('script[src*="apda-home.js"]')).toHaveCount(0);
        const plain = await browser.newPage({javaScriptEnabled: false});
        await plain.route('**/*', route => route.request().url().startsWith(base) ? route.continue() : route.abort());
        await plain.goto(url);
        await plain.fill('#team-count', '24');
        await Promise.all([
            plain.waitForURL(location => location.searchParams.get('teams') === '24'),
            plain.getByRole('button', {name: 'Calculate'}).click(),
        ]);
        await expect(plain.locator('[data-points=team] tbody tr:visible td')).toHaveText(['13', '9', '3.75', '0.5']);
        expect(errors).toEqual([]);
        console.log('Calculator routes, phone tables, reload, projections and non-JS forms verified');
    } finally {
        await browser.close();
    }
}
