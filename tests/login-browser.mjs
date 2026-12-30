import { chromium, expect } from '@playwright/test';
import { readFile } from 'node:fs/promises';

// Install the same external WordPress branding files as the production login.
export async function testLogin(playground) {
    const content = '/wordpress/wp-content/';
    const assets = new URL('../scripts/deploy/', import.meta.url);
    await playground.writeFile(content + 'mu-plugins/apda-brand.php', await readFile(new URL('apda-brand.php', assets)));
    await playground.mkdir(content + 'apda-nav');
    for (const name of ['apda-nav.css', 'apda-nav.js']) {
        await playground.writeFile(content + 'apda-nav/' + name, await readFile(new URL('apda-nav/' + name, assets)));
    }

    const browser = await chromium.launch();
    try {
        const base = process.env.FORUM_URL;
        const page = await browser.newPage({viewport: {width: 320, height: 720}});
        await page.route('**/*', route => route.request().url().startsWith(base) ? route.continue() : route.abort());
        const destination = 'https://results.apda.online/?example=keep';
        const login = base + '/wp-login.php';
        await page.goto(login + '?redirect_to=' + encodeURIComponent(destination));
        // CAPTCHA 4WP ships one rule in its stylesheet and another in the footer.
        const captchaStyles = {content: `
            #login { width: 350px !important; }
            .login #login, .login #lostpasswordform { min-width: 350px !important; }
        `};
        await page.addStyleTag(captchaStyles);
        await expect(page.locator('#login')).toHaveCSS('width', '288px');
        const nav = page.locator('.apda-unified-nav');
        await expect(nav).toHaveCSS('height', '56px');
        await expect(nav).toHaveCSS('font-family', /Roboto Slab/);
        await expect(nav).toHaveCSS('background-color', 'rgb(2, 95, 176)');
        await expect(nav.locator('.apda-pillar-link')).toHaveCount(3);
        await expect(nav.locator('.apda-pillar-link').first()).toHaveCSS('height', '44px');
        await expect(page.locator('#login h1 a')).toHaveText('Sign in to APDA');
        await expect(page.locator('#loginform input[name=redirect_to]')).toHaveValue(destination);
        await expect(page.locator('#login h1 a')).toHaveAttribute('href', 'https://results.apda.online/');
        await expect(page.locator('.apda-hdr-auth, .apda-dr-auth')).toHaveCount(0);
        await page.click('#apda-theme-toggle');
        await expect(page.locator('body')).toHaveCSS('background-color', 'rgb(16, 17, 18)');
        await page.click('#apda-mobile-toggle');
        await expect(page.locator('#apda-mobile-drawer')).toBeVisible();
        await page.click('#apda-mobile-close');
        expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBe(320);
        await page.click('#loginform .wp-hide-pw');
        await expect(page.locator('#user_pass')).toHaveAttribute('type', 'text');
        await expect(page.locator('#nav')).toHaveCSS('color', 'rgb(188, 197, 208)');
        await expect(page.locator('#nav a').last()).toHaveCSS('color', 'rgb(150, 203, 255)');
        await page.click('#nav a[href*="lostpassword"]');
        await expect(page.locator('#lostpasswordform')).toBeVisible();
        await page.addStyleTag(captchaStyles);
        expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBe(320);
        await page.goto(login + '?interim-login=1');
        await expect(nav).toHaveCount(0);
        await page.setViewportSize({width: 1280, height: 850});
        await page.goto(login);
        await page.addStyleTag(captchaStyles);
        await expect(page.locator('#login')).toHaveCSS('width', '394px');
        await expect(nav).toHaveCSS('background-color', 'rgb(2, 95, 176)');
        // WordPress schedules autofocus after load and can interrupt a password fill.
        await page.locator('#user_login:focus, #user_pass:focus').waitFor();
        await page.fill('#user_login', 'admin');
        await page.fill('#user_pass', 'password');
        await page.click('#wp-submit');
        await page.waitForURL(/wp-admin/);
    } finally {
        await browser.close();
    }
}
