import { expect, test } from '@playwright/test';
import fs from 'node:fs';

for (const [name, viewport] of [
    ['desktop', { width: 1366, height: 768 }],
    ['phone', { width: 390, height: 844 }],
] as const) {
    test(`streamer clock is immediately visible after login on ${name}`, async ({ page }) => {
        test.setTimeout(90_000);
        page.setDefaultTimeout(15_000);
        const fixture = JSON.parse(fs.readFileSync('storage/handbook-screenshot-fixtures.json', 'utf8'));
        expect(fixture.streamer_email).toBeTruthy();
        await page.setViewportSize(viewport);
        await page.goto('/admin/login');
        await page.fill('input[type="email"]', fixture.streamer_email);
        await page.fill('input[type="password"]', 'demopassword');
        await page.click('button[type="submit"]');
        await page.waitForURL(url => url.pathname.startsWith('/admin') && !url.pathname.startsWith('/admin/login'));
        const clock = page.locator('[data-vx-page="streamer-home"] [data-vx="clock-widget"]');
        await expect(clock).toBeVisible();
        // First-time accounts receive the optional buddy chooser. A real user
        // can continue without choosing; dismiss it through the visible control.
        const buddy = page.getByRole('dialog', { name: 'Choose your dashboard buddy' });
        if (await buddy.isVisible()) {
            await buddy.getByRole('button', { name: 'Skip for now' }).click();
            await expect(buddy).toBeHidden();
        }
        const hero = page.locator('.vsh-hero');
        await expect(clock).toHaveCount(1);
        await expect(clock).toBeVisible();
        await expect(hero).toBeVisible();
        expect((await clock.boundingBox())!.y).toBeLessThan((await hero.boundingBox())!.y);

        // Use the actual existing actions against the isolated seeded database.
        const inButton = clock.getByRole('button', { name: 'Clock in', exact: true });
        const outButton = clock.getByRole('button', { name: 'Clock out', exact: true });
        if (await outButton.isVisible()) {
            await outButton.click();
            await expect(inButton).toBeVisible();
        }
        await expect(inButton).toBeInViewport();
        await inButton.click();
        await expect(outButton).toBeVisible();
        await outButton.click();
        await expect(inButton).toBeVisible();
    });
}
