import { test, expect, type Page } from '@playwright/test';
import fs from 'node:fs';

const ROOT = 'public/guide/manual';
const FIXTURES = 'storage/handbook-screenshot-fixtures.json';
const EMAIL = 'dev@vortexbreaks.com';
const PASSWORD = 'devpassword';
const STREAMER_EMAIL = 'handbook-streamer@example.test';
const STREAMER_PASSWORD = 'HandbookFixture123!';

test.use({ video: 'off' });

type Fixtures = {
    show_id: number;
    review_log_id: number;
    fulfillment_show_id: number;
    pay_run_id: number;
    streamer_show_id: number;
};

function fixtures(): Fixtures {
    return JSON.parse(fs.readFileSync(FIXTURES, 'utf8')) as Fixtures;
}

async function visit(page: Page, url: string) {
    let lastError: unknown;
    for (let attempt = 0; attempt < 3; attempt++) {
        try {
            await page.goto(url, { waitUntil: 'domcontentloaded' });
            await page.waitForLoadState('networkidle', { timeout: 8000 }).catch(() => {});
            await page.waitForTimeout(700);
            return;
        } catch (error) {
            lastError = error;
            await page.waitForTimeout(500);
        }
    }
    throw lastError;
}

async function login(page: Page, email = EMAIL, password = PASSWORD) {
    await visit(page, '/admin/login');
    await page.fill('input[type="email"]', email);
    await page.fill('input[type="password"]', password);
    await page.click('button[type="submit"]');
    await expect(page.locator('input[type="password"]')).toHaveCount(0);
    await page.waitForTimeout(900);
}

async function ready(page: Page) {
    await expect(page.locator('body')).toBeVisible({ timeout: 10000 });
    await page.waitForTimeout(800);
}

async function shot(page: Page, name: string) {
    fs.mkdirSync(ROOT, { recursive: true });
    await ready(page);
    await page.screenshot({ path: `${ROOT}/${name}.png`, fullPage: true, animations: 'disabled' });
}

async function mark(page: Page, targets: ReturnType<Page['locator']>[]) {
    for (const [index, target] of targets.entries()) {
        await expect(target).toBeVisible();
        await target.evaluate((element, number) => {
            const bounds = element.getBoundingClientRect();
            const label = document.createElement('span');
            label.textContent = `${number} →`;
            label.setAttribute('aria-hidden', 'true');
            Object.assign(label.style, {
                position: 'absolute',
                left: `${Math.max(4, bounds.left + window.scrollX - 34)}px`,
                top: `${bounds.top + window.scrollY - 12}px`,
                zIndex: '9999',
                pointerEvents: 'none',
                background: '#4c1d95',
                color: 'white',
                border: '2px solid white',
                borderRadius: '999px',
                padding: '2px 6px',
                font: 'bold 14px system-ui',
                boxShadow: '0 1px 4px #0006',
            });
            document.body.append(label);
        }, index + 1);
    }
}

test.describe('Help Center links and reader', () => {
    for (const role of ['Admin', 'Streamer']) {
        test(`${role} opens role-specific help`, async ({ page }) => {
            if (role === 'Admin') {
                await login(page);
            } else {
                await login(page, STREAMER_EMAIL, STREAMER_PASSWORD);
            }

            await visit(page, '/admin/help-guides');
            await expect(page.getByRole('heading', { name: 'PDF guides' })).toBeVisible();
            const adminGuide = page.getByRole('heading', { name: 'Admin, users & payroll' });
            if (role === 'Admin') await expect(adminGuide).toBeVisible();
            else await expect(adminGuide).toHaveCount(0);

            for (const link of await page.getByRole('link', { name: /^(Download|Inventory workflows in the app|Your role & workflow|Operations handbook)$/ }).all()) {
                const href = await link.getAttribute('href');
                expect(href).toBeTruthy();
                const response = await page.request.get(href!, { maxRedirects: 0 });
                expect(response.status(), href!).toBe(200);
            }

            const guide = role === 'Admin' ? 'Admin, users & payroll' : 'Streamer guide';
            await page.locator('article').filter({ has: page.getByRole('heading', { name: guide, exact: true }) }).getByRole('button', { name: 'Read here' }).click();
            const reader = page.getByRole('dialog', { name: guide });
            await expect(reader).toBeVisible();
            await reader.getByRole('button', { name: 'Plain PDF' }).click();
            await expect(reader.locator('iframe')).toBeVisible();
            await reader.getByRole('button', { name: 'Close guide' }).click();
            await expect(reader).toHaveCount(0);
            expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(page.viewportSize()!.width + 1);

            const handbookLink = page.getByRole('link', { name: 'Operations handbook' });
            if (await handbookLink.count()) {
                await handbookLink.click();
                await page.getByRole('button', { name: 'Shows & Streams', exact: true }).click();
                await page.getByRole('searchbox', { name: 'Search handbook' }).fill('Complete the streamer report');
                await expect(page.getByRole('heading', { name: 'Complete the streamer report', exact: true })).toBeVisible();
                const reportPage = page.getByRole('link', { name: /Open page for Complete the streamer report/ });
                await expect(reportPage).toBeVisible();
                expect((await page.request.get((await reportPage.getAttribute('href'))!, { maxRedirects: 0 })).status()).toBe(200);

                await page.getByRole('searchbox', { name: 'Search handbook' }).fill('Review as an admin');
                if (role === 'Admin') {
                    await expect(page.getByRole('heading', { name: 'Review as an admin', exact: true })).toBeVisible();
                } else {
                    await expect(page.getByText('Nothing matches', { exact: false })).toBeVisible();
                }
                expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(page.viewportSize()!.width + 1);
            }
        });
    }
});

test.describe('Current operational handbook screenshots', () => {
    test.skip(({ viewport }) => !!viewport && viewport.width < 1000, 'Handbook assets use the desktop layout');

    test('streamer dashboard and report', async ({ page }) => {
        const data = fixtures();
        await login(page, STREAMER_EMAIL, STREAMER_PASSWORD);
        await expect(page.getByRole('heading', { name: 'My Dashboard' })).toBeVisible();
        await mark(page, [
            page.locator('.vsh-next'),
            page.getByRole('navigation', { name: 'Report views' }),
            page.locator('.vsh-grid').getByRole('heading', { name: 'Sample show for the handbook' }),
        ]);
        await shot(page, 'ops-streamer-home');

        await visit(page, `/admin/end-of-stream?showId=${data.streamer_show_id}`);
        await mark(page, [
            page.getByRole('heading', { name: 'Your time' }),
            page.getByRole('heading', { name: /What did you use/ }),
            page.getByRole('button', { name: 'Submit report', exact: true }).filter({ visible: true }).first(),
        ]);
        await shot(page, 'ops-streamer-report');
    });
    test('shows and admin review', async ({ page }) => {
        const data = fixtures();
        await login(page);

        await visit(page, '/admin/shows');
        await shot(page, 'ops-shows-command-center');

        await visit(page, `/admin/shows/${data.show_id}`);
        await expect(page.getByText('Show Workspace', { exact: true })).toBeVisible({ timeout: 10000 });
        await shot(page, 'ops-show-workspace');

        // StreamerLogResource registers its edit workspace at /{record}, not /{record}/edit.
        await visit(page, `/admin/streamer-logs/${data.review_log_id}`);
        await expect(page.getByText(/Admin Review Workspace|Streamer Report/).first()).toBeVisible({ timeout: 10000 });
        await shot(page, 'ops-admin-review');
    });

    test('fulfillment', async ({ page }) => {
        const data = fixtures();
        await login(page);

        await visit(page, '/admin/fulfillment-center');
        await shot(page, 'ops-fulfillment-center');

        await visit(page, `/admin/fulfillment-center/${data.fulfillment_show_id}`);
        await expect(page.getByText(/Packing Workstation|Pack Show/).first()).toBeVisible({ timeout: 10000 });
        await shot(page, 'ops-packing-workstation');
    });

    test('payroll and pay run', async ({ page }) => {
        const data = fixtures();
        await login(page);

        await visit(page, '/admin/payroll-overview');
        await shot(page, 'ops-payroll-command-center');

        await visit(page, `/admin/weekly-payout-batches/${data.pay_run_id}`);
        await expect(page.getByText(/Pay Run Workspace|Run Total|Total Payroll/).first()).toBeVisible({ timeout: 10000 });
        await shot(page, 'ops-pay-run-workspace');
    });
});
