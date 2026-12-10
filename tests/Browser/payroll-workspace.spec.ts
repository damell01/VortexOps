import { test, expect } from '@playwright/test';
import fs from 'node:fs';

test('payroll workspace, full-width creation and persistent clock reminder', async ({ page }, testInfo) => {
    await page.goto('/admin/login');
    await page.fill('input[type="email"]', 'dev@vortexbreaks.com');
    await page.fill('input[type="password"]', 'devpassword');
    await page.click('button[type="submit"]');
    await page.waitForURL(url => !url.pathname.endsWith('/login'));
    await page.goto('/admin/timekeeping');
    const banner = page.locator('[data-vx="global-clock-banner"]');
    if (!(await banner.getByText('You are clocked in', { exact: true }).isVisible())) {
        await page.locator('[data-vx="clock-widget"]').getByRole('button', { name: 'Clock in', exact: true }).click();
    }
    await expect(banner.getByText('You are clocked in', { exact: true })).toBeVisible();
    await page.goto('/admin/payroll-overview');
    await expect(page.getByRole('heading', { name: 'Payout trend', exact: true })).toBeVisible();
    await expect(banner.getByText('You are clocked in', { exact: true })).toBeVisible();
    fs.mkdirSync('tests/Browser/screenshots/payroll-workspace', { recursive: true });
    await page.screenshot({ path: `tests/Browser/screenshots/payroll-workspace/overview-${testInfo.project.name}.png`, fullPage: true });
    expect(await page.evaluate(() => document.documentElement.scrollWidth > innerWidth + 2)).toBe(false);
    await page.goto('/admin/payment-structures');
    await expect(banner.getByText('You are clocked in', { exact: true })).toBeVisible();
    await expect(page.getByRole('heading', { name: 'Rates & Adjustments', exact: true }).first()).toBeVisible();
    await expect(page.getByRole('link', { name: 'New Pay Run', exact: true })).toBeVisible();
    fs.mkdirSync('tests/Browser/screenshots/payroll-workspace', { recursive: true });
    await page.screenshot({ path: `tests/Browser/screenshots/payroll-workspace/rates-${testInfo.project.name}.png`, fullPage: true });
    const createType = page.getByRole('link', { name: '+ Create run', exact: true }).first();
    await expect(createType).toBeVisible();
    await createType.click();
    await expect(page.getByRole('heading', { name: 'New Pay Run', exact: true })).toBeVisible();
    await expect(page.getByText('Set up the run', { exact: true })).toBeVisible();
    await expect(banner.getByText('You are clocked in', { exact: true })).toBeVisible();
    // Select the required business on both desktop and mobile.
    const business = page.locator('main select[id$="business_id"]');
    console.log('Initial wizard fields:', await page.locator('main').innerText());
    await expect(business).toBeVisible();
    if (!(await business.inputValue())) {
        const options = await business.locator('option:not(:disabled)').evaluateAll(nodes => nodes.map(node => (node as HTMLOptionElement).value).filter(Boolean));
        expect(options.length).toBeGreaterThan(0);
        if (options.length) {
            await Promise.all([
                page.waitForResponse(response => response.request().method() === 'POST' && response.url().includes('/livewire') && response.ok()),
                business.selectOption(options[0]),
            ]);
        }
    }
    await expect(business).not.toHaveValue('');
    const next = page.getByRole('button', { name: 'Next', exact: true });
    await next.click();
    try {
        await expect(page.getByText('Choose the dates', { exact: true })).toBeVisible({ timeout: 15000 });
    } catch (error) {
        console.log('Wizard diagnostic:', await page.locator('main').innerText());
        console.log('Wizard fields:', await page.locator('main select, main input').evaluateAll(nodes => nodes.map(node => ({ id: node.id, value: (node as HTMLInputElement).value, required: (node as HTMLInputElement).required, visible: !!node.getClientRects().length }))));
        throw error;
    }
    await next.click();
    // Other-payment types include an additional recipient step.
    const recipients = page.getByText('Recipients and payment amounts', { exact: true });
    await expect(page.getByText('Add a note', { exact: true }).or(recipients).filter({ visible: true })).toBeVisible();
    if (await recipients.isVisible()) {
        await expect(page.getByText('Payment description', { exact: true })).toBeVisible();
    } else {
        await expect(page.getByRole('button', { name: 'Create draft pay run', exact: true })).toBeVisible();
    }
    await page.screenshot({ path: `tests/Browser/screenshots/payroll-workspace/create-${testInfo.project.name}.png`, fullPage: true });
    const overflow = await page.evaluate(() => document.documentElement.scrollWidth > innerWidth + 2);
    expect(overflow).toBe(false);
    await banner.getByRole('button', { name: 'Clock out', exact: true }).click();
    await expect(banner.getByText('You are clocked in', { exact: true })).toHaveCount(0);
    await page.goto('/admin/payment-structures');
    await expect(banner.getByText('You are clocked in', { exact: true })).toHaveCount(0);
});
