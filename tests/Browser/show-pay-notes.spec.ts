import { test, expect } from '@playwright/test';

// Keep this two-row regression bounded independently of the longer guide captures.
// Video recording is unnecessary here and can delay browser teardown.
test.use({ actionTimeout: 10_000, navigationTimeout: 30_000, video: 'off', screenshot: 'only-on-failure' });
test.setTimeout(90_000);

const warnings = [
    '1 with no known shipping service counted as packages',
    '1 with conflicting shipping services counted as packages',
    'shipment count used 3 differs from report total 7',
];

test('show pay warnings are readable once by keyboard and touch', async ({ page }, testInfo) => {
    await page.goto('/admin/login');
    await page.fill('input[type="email"]', 'streamer-pay@example.test');
    await page.fill('input[type="password"]', 'password');
    await page.click('button[type="submit"]');
    await page.waitForURL(url => url.pathname.startsWith('/admin') && !url.pathname.startsWith('/admin/login'));
    // The login redirect is the actual dashboard entry point. Do not interrupt
    // the first navigation with a second goto, and bring the Livewire lazy
    // widget wrapper into the viewport before waiting on its rendered rows.
    const dashboard = page.locator('[data-vx-page="streamer-home"]');
    await expect(dashboard.getByRole('heading', { name: 'My Dashboard', exact: true })).toBeVisible({ timeout: 30_000 });
    // Fresh fixture users are prompted to choose a dashboard buddy. Dismiss
    // that real onboarding dialog the same way a user does, then wait for
    // Livewire to remove its backdrop before interacting with the pay widget.
    const buddyDialog = page.getByRole('dialog', { name: 'Choose your dashboard buddy' });
    await expect(buddyDialog).toBeVisible();
    const skipBuddy = buddyDialog.getByRole('button', { name: 'Skip for now', exact: true });
    if (testInfo.project.name === 'mobile') {
        await skipBuddy.tap();
    } else {
        await skipBuddy.click();
    }
    await expect(buddyDialog).toBeHidden();
    await expect(page.locator('.vsh-modal-backdrop')).toBeHidden();
    console.log(`${testInfo.project.name}: dismissed dashboard buddy prompt using Skip for now`);

    const payWrapper = dashboard.locator(':scope > .pt-3');
    await expect(payWrapper).toHaveCount(1);
    await payWrapper.scrollIntoViewIfNeeded();
    await expect(payWrapper.locator('.vxpp')).toBeVisible({ timeout: 30_000 });
    // A loaded widget with absent rows is different from failing hydration.
    // Record only this isolated fixture's widget text, period, and row count.
    const widget = payWrapper.locator('.vxpp');
    console.log('Synthetic rendered pay widget: ' + JSON.stringify({
        text: await widget.innerText(),
        rows: await widget.locator('.vxpp-row').count(),
    }));
    await expect(widget.locator('.vxpp-row')).toHaveCount(2, { timeout: 10_000 });
    for (const [title, amount] of [['Synthetic wages only', '$85.00'], ['Synthetic combined estimate', '$141.50']]) {
        const row = page.locator('.vxpp-row').filter({ hasText: title });
        await expect(row).toBeVisible({ timeout: 30_000 });
        await expect(row.getByText(amount, { exact: true })).toBeVisible();
        console.log(`${testInfo.project.name}: ${title} amount verified; opening notes`);
        const summary = row.locator('summary');
        const note = row.locator('.vxpp-notes p');
        await expect(summary).toBeVisible();
        await expect(note).not.toBeVisible();
        if (testInfo.project.name === 'mobile') {
            await summary.tap();
        } else {
            await summary.focus();
            await expect(summary).toBeFocused();
            await summary.press('Enter');
        }
        await expect(note).toBeVisible();
        console.log(`${testInfo.project.name}: ${title} notes opened`);
        const text = await note.innerText();
        for (const warning of warnings) expect(text.split(warning).length - 1).toBe(1);
        expect(await note.evaluate(el => el.scrollWidth <= el.clientWidth + 2)).toBe(true);
        await expect(row.getByText(amount, { exact: true })).toBeVisible();
        expect(await row.evaluate(el => el.getBoundingClientRect().right <= innerWidth + 2)).toBe(true);
        console.log(`${testInfo.project.name}: ${title} verified three unique warnings, preserved amount, and no horizontal clipping`);
    }
    console.log(`${testInfo.project.name}: show pay note assertions passed`);
});
