import { test, expect } from '@playwright/test';
import fs from 'node:fs';

const authState = 'storage/mobile-report-browser-auth.json';
test.use({ storageState: authState, actionTimeout: 10000 });
test.beforeAll(async ({ browser }) => {
    if (fs.existsSync(authState)) return;
    const context = await browser.newContext({ storageState: undefined });
    const page = await context.newPage();
    await page.goto('http://127.0.0.1:8000/admin/login');
    await page.locator('input[type=email]').fill('dev@vortexbreaks.com');
    await page.locator('input[type=password]').fill('devpassword');
    await page.locator('button[type=submit]').click();
    await expect(page.locator('input[type=password]')).toHaveCount(0, { timeout: 20000 });
    await context.storageState({ path: authState });
    await context.close();
});

const pages = ['inventory-items', 'inventory-report', 'inventory-age', 'inventory-analytics', 'inventory-value-dashboard', 'inventory-velocity-analytics', 'reports', 'streamer-analytics', 'shows', 'payroll-overview'];

for (const width of [320, 390, 430, 768, 1440]) {
    test(`inventory and reports fit ${width}px`, async ({ page }, testInfo) => {
        test.setTimeout(240000);
        await page.setViewportSize({ width, height: 900 });
        for (const path of pages) {
            const response = await page.goto(`/admin/${path}`);
            expect(response?.status(), path).toBe(200);
            // Navigation has loaded its CSS. Wait for the actual page and
            // fonts before measuring layout; background requests are unrelated.
            await page.evaluate(() => document.fonts.ready.then(() => undefined));
            await expect(page.locator('.fi-main')).toBeVisible();
            const overflow = await page.evaluate(() => {
                const viewport = document.documentElement.clientWidth;
                return [...document.querySelectorAll('.fi-main, .fi-page-content, .vx-report, .vx-report .grid, .vx-kpis, .vx-catalog-grid, .vx-mobile-report-table')]
                    .filter((el) => el.getBoundingClientRect().width && (el.getBoundingClientRect().right > viewport + 2 || el.getBoundingClientRect().left < -2))
                    .map((el) => {
                        const ancestors = []; let parent = el.parentElement;
                        while (parent && ancestors.length < 5) { const css = getComputedStyle(parent); ancestors.push({ class: parent.className, width: parent.getBoundingClientRect().width, minWidth: css.minWidth, display: css.display }); parent = parent.parentElement; }
                        return { class: el.className, width: el.getBoundingClientRect().width, ancestors };
                    });
            });
            expect(overflow, `${path} at ${width}`).toEqual([]);
            const clippedValues = await page.locator('.vx-kpi-value, .vx-an-kpi-value, .vx-metric-value').evaluateAll((elements) => elements.filter((el) => el.getBoundingClientRect().width && el.scrollWidth > el.clientWidth + 2).map((el) => el.textContent));
            expect(clippedValues, `${path} KPI values at ${width}`).toEqual([]);
            if (path === 'inventory-items' && width < 1024) {
                await expect(page.getByRole('button', { name: 'Table', exact: true })).toBeVisible();
                await expect(page.locator('.vx-catalog-view')).toBeVisible();
                if (width < 640) {
                    const columns = await page.locator('.vx-catalog-grid').evaluate((el) => getComputedStyle(el).gridTemplateColumns.trim().split(/\s+/).length);
                    expect(columns, 'Phone cards must have enough room for prices and actions').toBe(1);
                }
                const custom = page.getByRole('button', { name: 'Open navigation', exact: true });
                if (await custom.count()) {
                    const drawerSignals = await page.evaluateHandle(() => {
                        const signals: Array<Record<string, string | boolean | number>> = [];
                        const collect = (event: Event) => {
                            if (event instanceof KeyboardEvent && event.key !== 'Escape') return;
                            const target = event.target instanceof Element ? event.target : null;
                            signals.push({
                                type: event.type,
                                trusted: event.isTrusted,
                                source: target?.closest('.vx-mobile-menu-backdrop') ? 'backdrop'
                                    : target?.closest('#vx-mobile-navigation') ? 'drawer'
                                        : event.target === document ? 'document' : 'outside',
                                at: performance.now(),
                            });
                            if (signals.length > 40) signals.shift();
                        };
                        for (const name of ['keydown', 'click', 'focusin', 'livewire:navigate', 'livewire:navigating', 'vx-open-mobile-menu']) {
                            window.addEventListener(name, collect, { capture: true });
                        }
                        return signals;
                    });
                    try {
                        await custom.click();
                        const menu = page.getByRole('dialog', { name: 'Main navigation' });
                        await expect(menu).toBeVisible();
                        // Exercise the cleanup module even when it arrives after the
                        // drawer opens (the Safari timing that previously closed it).
                        await page.waitForFunction(() => performance.getEntriesByType('resource').some((entry) => /modal-lifecycle-.*\.js/.test(entry.name)));
                        await page.evaluate(async () => {
                            const url = performance.getEntriesByType('resource').find((entry) => /modal-lifecycle-.*\.js/.test(entry.name))!.name;
                            const cleanup = await import(url);
                            cleanup.reconcile();
                        });
                        await expect(menu).toBeVisible();
                        await menu.getByRole('button', { name: /Inventory/ }).first().click();
                        await expect(menu.locator('a[href$="/admin/inventory-items"]')).toBeVisible();
                        await page.keyboard.press('Escape');
                        await expect(menu).toBeHidden();
                        await expect(page.locator('.vx-mobile-menu-overlay')).toBeHidden();
                        const more = page.getByRole('button', { name: 'Open full menu' });
                        await ((await more.count()) ? more : custom).click();
                        await expect(menu, 'Drawer reopens after Escape').toBeVisible();
                        const close = menu.getByRole('button', { name: 'Close navigation', exact: true });
                        await expect(close).toBeVisible();
                        await page.screenshot({ path: `tests/Browser/output/mobile-menu-${testInfo.project.name}-${width}.png` });
                        await close.click();
                        await expect(menu, 'Close button dismisses the reopened drawer').toBeHidden();
                    } catch (error) {
                        await testInfo.attach('mobile-drawer-event-order', {
                            body: JSON.stringify(await drawerSignals.jsonValue(), null, 2),
                            contentType: 'application/json',
                        });
                        throw error;
                    }
                } else {
                    await page.locator('.fi-topbar-open-sidebar-btn').click();
                    await expect(page.locator('.fi-sidebar')).toBeVisible();
                    await page.locator('.fi-topbar-close-sidebar-btn').click();
                }
            }
            await page.screenshot({ path: `tests/Browser/output/mobile-pass-${testInfo.project.name}-${width}-${path}.png`, fullPage: true });
        }
    });
}

test('inventory table remains selectable when resized to mobile', async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto('/admin/inventory-items');
    await page.getByRole('button', { name: 'Table', exact: true }).click();
    await expect(page.locator('.vx-inventory-items-panel')).toBeVisible();
    await page.setViewportSize({ width: 390, height: 844 });
    await expect(page.locator('.vx-inventory-items-panel')).toBeVisible();
    await expect(page.getByRole('button', { name: 'Table', exact: true })).toBeVisible();
    await page.getByRole('button', { name: 'Cards', exact: true }).click();
    await expect(page.locator('.vx-inventory-items-panel')).toBeHidden();
    await expect(page.locator('.vx-catalog-view')).toBeVisible();
});

test('phone resource tables start with a compact page', async ({ page }) => {
    await page.setViewportSize({ width:390, height:844 });
    await page.setExtraHTTPHeaders({ 'User-Agent': 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) Mobile' });
    await page.goto('/admin/shows');
    await page.waitForLoadState('networkidle');
    const rows = page.locator('.fi-ta-table tbody tr.fi-ta-row');
    await expect(rows.first()).toBeVisible();
    expect(await rows.count()).toBeLessThanOrEqual(10);
    const heights = await page.locator('.fi-ta-table tbody tr.fi-ta-row').evaluateAll(rows => rows.map(row => row.getBoundingClientRect().height));
    expect(Math.max(...heights)).toBeLessThan(500);
    await page.screenshot({path:'tests/Browser/output/phone-compact-shows.png',fullPage:true});
});
