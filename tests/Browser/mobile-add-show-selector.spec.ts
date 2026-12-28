import { test, expect } from '@playwright/test';

test('Add show keeps streamer selection usable on a phone', async ({ page }) => {
    test.setTimeout(90000);
    page.setDefaultTimeout(10000);
    await page.setViewportSize({ width: 390, height: 844 });
    await page.goto('/admin/login');
    await page.getByRole('textbox', { name: /email/i }).fill('owner@example.test');
    await page.locator('input[type="password"]').fill('handbook-fixture-password');
    await page.locator('button[type="submit"]').click();
    await page.waitForURL(url => url.pathname.startsWith('/admin') && url.pathname !== '/admin/login');

    await page.goto('/admin/shows-overview');
    await page.getByRole('button', { name: /^add show$/i }).first().click();
    const modal = page.locator('.fi-modal-open .fi-modal-window').last();
    await expect(modal).toBeVisible();
    const choices = modal.locator('.vx-add-show-streamers');
    await expect(choices).toBeVisible();
    const checkboxes = choices.getByRole('checkbox');
    await expect(checkboxes.first()).toBeVisible();
    // The list is independent of the whole form and must not overflow the viewport.
    const bounds = await choices.boundingBox();
    expect(bounds).not.toBeNull();
    expect(bounds!.height).toBeLessThanOrEqual(241);
    expect(await choices.evaluate(el => getComputedStyle(el).overflowY)).toBe('auto');

    const first = checkboxes.first();
    const value = await first.getAttribute('value');
    expect(await first.evaluate(el => getComputedStyle(el).appearance)).not.toBe('none');
    await first.check();
    await expect(first).toBeChecked();

    const search = modal.getByRole('searchbox', { name: 'Start typing to search...' });
    await search.fill('no-such-streamer-987654');
    await expect(checkboxes.filter({ visible: true })).toHaveCount(0);
    await search.fill('');
    await expect(choices.locator('input[type="checkbox"]').filter({ visible: true }).first()).toBeChecked();
    expect(await first.getAttribute('value')).toBe(value);

    const submit = modal.getByRole('button', { name: /^add show$/i });
    await submit.scrollIntoViewIfNeeded();
    await expect(submit).toBeInViewport();
    await expect(modal.getByRole('heading', { name: /^add show$/i })).toBeInViewport();
    await page.screenshot({ path: 'tests/Browser/output/mobile-add-show-selector.png' });
    await modal.getByRole('button', { name: /^cancel$/i }).click();
    await expect(modal).toBeHidden();
});
