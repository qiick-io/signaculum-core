import { mkdirSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { chromium } from 'playwright';

const root = dirname(dirname(fileURLToPath(import.meta.url)));
const outDir = join(root, 'docs/screenshots/blueprint-adoption');
const baseUrl = process.env.APP_URL ?? 'http://127.0.0.1:8123';

mkdirSync(outDir, { recursive: true });

const screens = [
    { name: 'dashboard', path: '/dashboard' },
    { name: 'users', path: '/admin/users' },
    { name: 'organizations', path: '/organizations' },
    { name: 'settings-general', path: '/settings/general' },
];

const viewports = [
    { name: 'desktop', width: 1280, height: 800 },
    { name: 'mobile-390', width: 390, height: 844 },
];

const themes = ['light', 'dark'];

async function login(page) {
    await page.goto(`${baseUrl}/login`, { waitUntil: 'networkidle' });
    await page.locator('input[name="email"]').fill('superadmin@example.com');
    await page.locator('input[name="password"]').fill('password');
    await page.locator('button[type="submit"]').first().click();
    await page.waitForURL('**/dashboard**', { timeout: 30000 });
}

async function setTheme(page, theme) {
    await page.evaluate((nextTheme) => {
        localStorage.setItem('appearance', nextTheme);
        document.documentElement.classList.toggle('dark', nextTheme === 'dark');
    }, theme);
}

const browser = await chromium.launch({ headless: true });
const context = await browser.newContext();
const page = await context.newPage();

await login(page);

for (const theme of themes) {
    await setTheme(page, theme);

    for (const viewport of viewports) {
        await page.setViewportSize({
            width: viewport.width,
            height: viewport.height,
        });

        for (const screen of screens) {
            await page.goto(`${baseUrl}${screen.path}`, {
                waitUntil: 'networkidle',
            });
            await page.waitForTimeout(400);
            const fileName = `${screen.name}-${theme}-${viewport.name}.png`;
            await page.screenshot({
                path: join(outDir, fileName),
                fullPage: false,
            });
            console.log(`wrote ${fileName}`);
        }
    }
}

await browser.close();
