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
            const response = await page.goto(`/admin/${path}`, { waitUntil: 'domcontentloaded' });
            expect(response?.status(), path).toBe(200);
            await expect(page.locator('.fi-main')).toBeVisible();
            await page.evaluate(() => document.fonts.ready);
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
                    const inventory = menu.getByRole('button', { name: /Inventory/ }).first();
                    if (await inventory.getAttribute('aria-expanded') !== 'true') await inventory.click();
                    await expect(menu.locator('a[href$="/admin/inventory-items"]')).toBeVisible();
                    await page.keyboard.press('Escape');
                    await expect(menu).toBeHidden();
                    await expect(custom).toHaveAttribute('aria-expanded', 'false');
                    await expect.poll(() => page.evaluate(() => [document.body, document.documentElement].every(el => el.style.overflow !== 'hidden' && el.style.overflowY !== 'hidden'))).toBe(true);
                    await custom.click();
                    await expect(menu).toBeVisible();
                    await page.screenshot({ path: `tests/Browser/output/mobile-menu-${testInfo.project.name}-${width}.png` });
                    await menu.getByRole('button', { name: 'Close navigation', exact: true }).click();
                    await expect(menu).toBeHidden();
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

test('table selection survives resizing and cards remain available', async ({ page }, testInfo) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    await page.goto('/admin/inventory-items');
    await page.getByRole('button', { name: 'Table', exact: true }).click();
    await expect(page.locator('.vx-inventory-items-panel')).toBeVisible();
    await page.setViewportSize({ width: 390, height: 844 });
    await expect(page.locator('.vx-inventory-items-panel')).toBeVisible();
    expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(391);
    await page.getByRole('button', { name: 'Cards', exact: true }).click();
    await expect(page.locator('.vx-catalog-view')).toBeVisible();
    await expect(page.getByRole('button', { name: 'Table', exact: true })).toBeVisible();
});

test('phone resource tables start with a compact page', async ({ page }) => {
    await page.setViewportSize({ width:390, height:844 });
    await page.setExtraHTTPHeaders({ 'User-Agent': 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) Mobile' });
    await page.goto('/admin/shows', { waitUntil: 'domcontentloaded' });
    // Livewire and polling can keep the network busy after the table is ready.
    const rows = page.locator('.fi-ta-table tbody tr.fi-ta-row');
    await expect(rows.first()).toBeVisible({ timeout: 30000 });
    expect(await rows.count()).toBeLessThanOrEqual(10);
    const heights = await page.locator('.fi-ta-table tbody tr.fi-ta-row').evaluateAll(rows => rows.map(row => row.getBoundingClientRect().height));
    expect(Math.max(...heights)).toBeLessThan(500);
    await page.screenshot({path:'tests/Browser/output/phone-compact-shows.png',fullPage:true});
});

test('owner can enter labeled monthly expenses and see all four workbook totals on a phone', async ({ browser }) => {
    // This file normally reuses the signed-in non-owner session. Start clean.
    const context = await browser.newContext({ storageState: undefined, baseURL: 'http://127.0.0.1:8000', viewport: { width: 390, height: 844 } });
    try {
        const page = await context.newPage();
        await page.goto('/admin/login');
        await expect(page).toHaveURL(/\/admin\/login(?:[?#].*)?$/);
        await page.locator('input[type=email]').fill('finance-browser-owner@example.test');
        await page.locator('input[type=password]').fill('ci-expense-browser-only');
        await page.locator('button[type=submit]').click();
        await expect(page.locator('input[type=password]')).toHaveCount(0, { timeout: 20000 });

        await page.goto('/admin/accounting-reports?report=profit');
        const business = await page.locator('select[name="business"] option[value]:not([value=""])').first().getAttribute('value');
        expect(business).toMatch(/^\d+$/);
        const report = await page.goto(`/admin/accounting-reports?report=profit&business=${business}&from=2024-10-01&until=2024-10-31&expense_month=2024-10#expense-editor`);
        expect(report?.status()).toBe(200);
        const editor = page.locator('#expense-editor');
        await expect(editor).toBeVisible();
        const add = editor.getByRole('button', { name: 'Add monthly expense' });
        const rows = editor.locator('.inline-expense-item');
        await expect(rows).toHaveCount(0);

        await add.click();
        await rows.nth(0).getByLabel('Expense label').fill('Warehouse test entry');
        await rows.nth(0).getByRole('button', { name: /^Workbook category:/ }).click();
        await page.locator('.vx-compact-picker, .vx-picker-overlay').getByRole('button', { name: 'Expenses Included', exact: true }).click();
        await rows.nth(0).getByLabel('Amount ($)', { exact: true }).fill('125.50');
        await add.click();
        await rows.nth(1).getByLabel('Expense label').fill('Software test entry');
        await rows.nth(1).getByRole('button', { name: /^Workbook category:/ }).click();
        await page.locator('.vx-compact-picker, .vx-picker-overlay').getByRole('button', { name: 'Other Expenses', exact: true }).click();
        await rows.nth(1).getByLabel('Amount ($)', { exact: true }).fill('24.50');

        const totals = editor.locator('.expense-category-summary');
        await expect(totals.locator('div')).toHaveCount(4);
        await expect(totals.locator('div').filter({ has: page.getByText('Expenses Included', { exact: true }) })).toContainText('$125.50');
        await expect(totals.locator('div').filter({ has: page.getByText('Other Expenses', { exact: true }) })).toContainText('$24.50');
        await expect(totals.locator('div').filter({ has: page.getByText('Salaries Included', { exact: true }) })).toContainText('$0.00');
        await expect(totals.locator('div').filter({ has: page.getByText('Other Salaries', { exact: true }) })).toContainText('$0.00');
        await expect(editor.locator('.expense-entry-total')).toContainText('$150.00');
        await rows.nth(1).getByRole('button', { name: 'Remove', exact: true }).click();
        await expect(editor.locator('.expense-entry-total')).toContainText('$125.50');

        await editor.getByRole('button', { name: 'Recurring expenses', exact: true }).click();
        await expect(editor.getByRole('heading', { name: 'Recurring Expenses', exact: true })).toBeVisible();
        await expect(editor.getByRole('button', { name: 'Save monthly expenses', exact: true })).toBeHidden();
        // No expense form is submitted; persistence is covered by the accounting feature suite.
    } finally {
        await context.close();
    }
});
