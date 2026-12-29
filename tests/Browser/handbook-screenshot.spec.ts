import { test, expect, type Page } from '@playwright/test';
import fs from 'node:fs';

const ROOT = 'public/guide/manual';
const FIXTURES = 'storage/handbook-screenshot-fixtures.json';
const EMAIL = 'dev@vortexbreaks.com';
const PASSWORD = 'devpassword';
const OWNER_EMAIL = 'owner@example.test';
const OWNER_PASSWORD = 'handbook-fixture-password';

type Fixtures = {
    show_id: number;
    review_log_id: number;
    fulfillment_show_id: number;
    pay_run_id: number;
    streamer_email: string | null;
    streamer_show_id: number;
    checklist_show_id: number;
};

function fixtures(): Fixtures {
    return JSON.parse(fs.readFileSync(FIXTURES, 'utf8')) as Fixtures;
}

async function visit(page: Page, url: string) {
    let lastError: unknown;
    for (let attempt = 0; attempt < 3; attempt++) {
        try {
            const response = await page.goto(url, { waitUntil: 'domcontentloaded' });
            if (!response?.ok()) throw new Error(`${url} returned HTTP ${response?.status()}`);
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
    await page.waitForURL(url => url.pathname.startsWith('/admin') && !url.pathname.startsWith('/admin/login'), { waitUntil: 'domcontentloaded' });
    await expect(page.locator('input[type="password"]')).toHaveCount(0);
    await page.waitForTimeout(900);
}

async function ready(page: Page) {
    await expect(page.locator('body')).toBeVisible({ timeout: 10000 });
    await page.evaluate(() => document.fonts.ready);
    await page.locator('.fi-main [wire\\:loading]:visible').first().waitFor({ state: 'hidden', timeout: 8000 }).catch(() => {});
    await page.waitForTimeout(800);
}

async function shot(page: Page, name: string, fullPage = false) {
    fs.mkdirSync(ROOT, { recursive: true });
    await ready(page);
    await page.screenshot({
        path: `${ROOT}/${name}.png`,
        fullPage,
        animations: 'disabled',
        caret: 'hide',
    });
}

test.use({ serviceWorkers: 'block', video: 'off' });

for (const role of ['Admin', 'Streamer']) {
    test(`${role} workspace links resolve`, async ({ page }) => {
        test.setTimeout(180_000);
        const data = fixtures();
        const isAdmin = role === 'Admin';
        if (!isAdmin) expect(data.streamer_email).toBeTruthy();
        await login(page, isAdmin ? EMAIL : data.streamer_email!, isAdmin ? PASSWORD : 'demopassword');
        await visit(page, isAdmin ? '/admin/help-guides?article=page.receiving' : '/admin/help-guides?article=page.end-of-stream');

        const manual = page.getByRole('region', { name: 'VortexOps manual' });
        await expect(manual).toBeVisible();
        const images = await manual.locator('figure img').evaluateAll(elements =>
            [...new Set(elements.map(element => (element as HTMLImageElement).src))],
        );
        expect(images.length).toBeGreaterThan(0);
        for (const url of images) {
            const response = await page.request.head(url);
            expect.soft(response.status(), url).toBe(200);
            expect.soft(response.headers()['content-type'], url).toContain('image/png');
            await response.dispose();
        }
        const links = await manual.getByRole('link', { name: 'Open workspace', includeHidden: true })
            .evaluateAll(elements => [...new Set(elements.map(element => (element as HTMLAnchorElement).href))]);
        expect(links.length).toBeGreaterThan(0);
        for (const href of links) {
            const response = await page.request.get(href);
            expect.soft(response.status(), href).toBe(200);
            expect.soft(new URL(response.url()).pathname, href).not.toMatch(/\/login|two-factor/);
            await response.dispose();
        }
    });

    test(`capture ${role} workspaces without screen references`, async ({ page }) => {
        test.setTimeout(300_000);
        const data = fixtures();
        const isAdmin = role === 'Admin';
        if (!isAdmin) expect(data.streamer_email).toBeTruthy();
        await login(page, isAdmin ? OWNER_EMAIL : data.streamer_email!, isAdmin ? OWNER_PASSWORD : 'demopassword');
        await visit(page, '/admin/help-guides');
        const links = await page.locator('#vx-manual [data-handbook-capture]').evaluateAll(elements =>
            elements.map(element => ({
                url: (element as HTMLAnchorElement).href,
                name: (element as HTMLElement).dataset.handbookCapture!,
            })),
        );
        for (const { url, name } of links) {
            const response = await page.goto(url, { waitUntil: 'domcontentloaded' });
            if (response?.ok() && new URL(page.url()).pathname === new URL(url).pathname) {
                await expect(page.locator('.fi-main')).toBeVisible();
                await shot(page, name);
            } else {
                expect.soft(response?.status(), `Capture ${name} at ${url}`).toBe(200);
                expect.soft(page.url(), `Capture ${name} at ${url}`).toBe(url);
            }
        }
        await visit(page, '/admin/help-guides');
        for (const { name } of links) {
            await expect(page.locator(`#vx-manual figure img[src$="/${name}.png"]`)).toHaveCount(1);
        }
    });
}

test.describe('Current operational handbook screenshots', () => {
    test('interactive manual search, navigation and screenshot', async ({ page }) => {
        await login(page);
        await visit(page, '/admin/help-guides?article=page.receiving');

        await expect(page).toHaveURL(/\/admin\/help-guides\?article=page\.receiving/);
        const manual = page.locator('#vx-manual');
        await expect(manual).toBeVisible();
        const reader = manual.locator('[x-ref="reader"]');
        const contents = manual.getByRole('navigation', { name: 'Manual contents' });
        const search = page.getByRole('searchbox', { name: 'Search help guides' });

        await expect(reader.getByRole('heading', { name: 'Receiving', exact: true })).toBeVisible();
        await expect(contents.getByRole('button', { name: 'Receiving', exact: true })).toHaveAttribute('aria-current', 'page');
        await expect(reader.getByRole('heading', { name: 'Screen reference' })).toBeVisible();
        await shot(page, 'ops-interactive-manual');

        await contents.getByRole('button', { name: 'Search', exact: true }).click();
        await expect(search).toBeFocused();
        await search.fill('stock quantity or average cost looks wrong');
        const result = contents.getByRole('button', { name: 'Stock quantity or average cost looks wrong', exact: true });
        await expect(result).toBeVisible();
        await result.click();
        await expect(reader.getByRole('heading', { name: 'Stock quantity or average cost looks wrong', exact: true })).toBeVisible();
        await expect(page).toHaveURL(/article=troubleshoot\.stock/);

        await search.fill('no-such-manual-topic-91283');
        await expect(contents.getByText('No matching articles. Try another search term.')).toBeVisible();
        await search.fill('');
        await page.goBack();
        await expect(reader.getByRole('heading', { name: 'Receiving', exact: true })).toBeVisible();

        await manual.getByRole('button', { name: 'Next', exact: true }).click();
        await expect(page).not.toHaveURL(/article=page\.receiving$/);
        await manual.getByRole('button', { name: 'Previous', exact: true }).click();
        await expect(reader.getByRole('heading', { name: 'Receiving', exact: true })).toBeVisible();

        await page.setViewportSize({ width: 390, height: 844 });
        await manual.getByRole('button', { name: 'Hide contents', exact: true }).click();
        await expect(contents).toBeHidden();
        await expect(reader.getByRole('heading', { name: 'Receiving', exact: true })).toBeVisible();
        await manual.getByRole('button', { name: 'Contents', exact: true }).click();
        await expect(contents).toBeVisible();
        await expect(manual).toBeVisible();
        expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(391);
        await page.screenshot({ path: 'tests/Browser/output/manual-mobile.png', fullPage: true });
    });

    const catalogue = [
        ['ops-dashboard', '/admin'],
        ['ops-inventory-list', '/admin/inventory-items'],
        ['ops-inventory-locations', '/admin/inventory-locations'],
        ['ops-inventory-movements', '/admin/inventory-movements'],
        ['ops-inventory-stock', '/admin/inventory-stocks'],
        ['ops-receiving-list', '/admin/pallets'],
        ['ops-receiving-create', '/admin/pallets/create'],
        ['ops-receiving-sessions', '/admin/receiving-sessions'],
        ['ops-receiving-analytics', '/admin/receiving-analytics'],
        ['ops-inventory-scanner', '/admin/inventory-scanner'],
        ['ops-vendors', '/admin/vendors'],
        ['ops-product-health', '/admin/product-health-dashboard'],
        ['ops-reports', '/admin/reports'],
        ['ops-whatnot-channels', '/admin/whatnot-channels'],
        ['ops-ingestion-logs', '/admin/show-ingestion-logs'],
        ['ops-streamers', '/admin/streamers'],
        ['ops-users', '/admin/users'],
        ['ops-activity-log', '/admin/activity-logs'],
        ['ops-settings', '/admin/app-settings'],
        ['ops-feature-flags', '/admin/feature-flags'],
    ] as const;

    test('refresh operational workspace screenshots', async ({ page }) => {
        test.setTimeout(300_000);
        await login(page, OWNER_EMAIL, OWNER_PASSWORD);
        for (const [name, route] of catalogue) {
            const response = await page.goto(route, { waitUntil: 'domcontentloaded' });
            const landedOnWorkspace = new URL(page.url()).pathname === route;
            expect.soft(response?.status(), route).toBe(200);
            expect.soft(landedOnWorkspace, route).toBeTruthy();
            if (!response?.ok() || !landedOnWorkspace) continue;
            await expect(page.locator('.fi-main')).toBeVisible();
            await shot(page, name);
        }
    });

    test('manual screenshot viewer and numbered instructions', async ({ page }) => {
        await login(page);
        await visit(page, '/admin/help-guides?article=page.receiving');
        const manual = page.locator('#vx-manual');
        const article = manual.locator('article[data-print-active="yes"]');
        const annotated = article.locator('figure').filter({ has: page.locator('.vx-doc-marker') }).first();
        await expect(annotated).toBeVisible();
        await expect(annotated.locator('.vx-doc-legend li').first()).toBeVisible();
        await annotated.locator('a').first().click();
        const dialog = manual.locator('dialog[open]');
        await expect(dialog).toBeVisible();
        await expect(dialog.locator('img')).toBeVisible();
        await dialog.getByRole('button', { name: 'Actual size', exact: true }).click();
        await expect(dialog.getByRole('button', { name: 'Fit image', exact: true })).toBeVisible();
        await shot(page, 'ops-manual-screenshot-viewer');
        await page.keyboard.press('Escape');
        await expect(dialog).toHaveCount(0);
    });

    test('capture current inventory and receiving creation forms', async ({ page }) => {
        await login(page, OWNER_EMAIL, OWNER_PASSWORD);
        for (const [name, route] of [
            ['ops-inventory-create', '/admin/inventory-items/create'],
            ['ops-location-create', '/admin/inventory-locations/create'],
            ['ops-vendor-create', '/admin/vendors/create'],
            ['ops-receiving-session-create', '/admin/receiving-sessions/create'],
        ]) {
            const response = await page.goto(route, { waitUntil: 'domcontentloaded' });
            expect(response?.ok(), route).toBeTruthy();
            await expect(page).toHaveURL(url => url.pathname === route);
            await expect(page.locator('.fi-main form').first()).toBeVisible();
            await shot(page, name);
        }
    });

    test('inventory card actions and stock forms', async ({ page }) => {
        await login(page, OWNER_EMAIL, OWNER_PASSWORD);
        await visit(page, '/admin/inventory-items');
        const card = page.locator('.vx-product-card').first();
        const add = card.getByRole('button', { name: 'Add stock', exact: true });
        await expect(add).toBeVisible();
        await card.screenshot({ path: `${ROOT}/ops-inventory-card-actions.png`, animations: 'disabled' });
        await add.click();
        const dialog = page.getByRole('dialog').filter({ visible: true }).last();
        await expect(dialog).toBeVisible();
        await expect(dialog.getByText(/Quantity to add/i).first()).toBeVisible();
        await dialog.screenshot({ path: `${ROOT}/ops-inventory-add-stock.png`, animations: 'disabled' });
        await page.keyboard.press('Escape');
        await expect(dialog).toBeHidden();
        await card.getByRole('link', { name: 'Stock', exact: true }).click();
        await expect(page).toHaveURL(/\/admin\/inventory-items\/\d+\/stock(?:\?.*)?$/);
        await expect(page.getByText('Move stock', { exact: true }).first()).toBeVisible();
        await shot(page, 'ops-inventory-manage-stock');
        // No mutation is submitted: these are documentation captures only.
    });

    test('streamer item picker and manual entry controls', async ({ page }) => {
        const data = fixtures();
        expect(data.streamer_email).toBeTruthy();
        await login(page, data.streamer_email!, 'demopassword');
        await visit(page, '/admin/end-of-stream?showId=' + data.streamer_show_id);
        await expect(page.locator('.fi-main')).toBeVisible();
        const browse = page.locator('button[wire\\:click="openBrowse"]:visible').first();
        await expect(browse).toBeVisible();
        await browse.click();
        const close = page.locator('button[wire\\:click="closeBrowse"]:visible').first();
        await expect(close).toBeVisible();
        await expect(page.locator('.vx-fx-big')).toBeHidden();
        const picker = page.getByRole('dialog', { name: 'Add items' }).locator('.vxw-sheet');
        await expect(picker).toBeVisible();
        await picker.screenshot({ path: `${ROOT}/ops-streamer-item-picker.png`, animations: 'disabled', caret: 'hide' });
        await close.click();
        await expect(close).toBeHidden();
        const manual = page.locator('button[wire\\:click="toggleManualItem"]:visible').first();
        await expect(manual).toBeVisible();
        await manual.click();
        await expect(page.locator('button[wire\\:click="addManualItemFromForm"]:visible')).toBeVisible();
        await shot(page, 'ops-streamer-unlisted-item');
    });

    test('streamer checklist requires every item on desktop and mobile', async ({ page }) => {
        test.setTimeout(120_000);
        page.setDefaultTimeout(10_000);
        const data = fixtures();
        expect(data.checklist_show_id).toBeGreaterThan(0);
        expect(data.streamer_email).toBeTruthy();
        await login(page, data.streamer_email!, 'demopassword');
        await visit(page, '/admin/end-of-stream?showId=' + data.checklist_show_id);

        for (const viewport of [{ width: 1440, height: 900 }, { width: 390, height: 844 }]) {
            await page.setViewportSize(viewport);
            const openChecklist = page.locator('button[wire\\:click="openSubmissionChecklist"]:visible').first();
            await expect(openChecklist).toBeVisible();
            await openChecklist.click({ timeout: 10_000 });
            // Filament's outer role=dialog wrapper can have zero dimensions even
            // when the fixed window is visibly open. Assert the actual rendered window.
            const dialog = page.locator('#end-of-stream-checklist .fi-modal-window');
            await expect(dialog).toBeVisible();
            const checkboxes = dialog.getByRole('checkbox');
            await expect(checkboxes).toHaveCount(7);
            await expect(dialog.locator('input[type=checkbox]:checked')).toHaveCount(0);
            const submit = dialog.getByRole('button', { name: 'Submit report', exact: true });
            await expect(submit).toBeDisabled();
            const progress = dialog.locator('.vx-checklist-progress');
            await expect(progress).toHaveText('0 of 7 complete');
            await checkboxes.first().check();
            await expect(progress).toHaveText('1 of 7 complete');
            await expect(submit).toBeDisabled();
            const markAll = dialog.getByRole('button', { name: 'Mark all complete', exact: true });
            await markAll.click();
            await expect(dialog.locator('input[type=checkbox]:checked')).toHaveCount(7);
            await expect(progress).toHaveText('7 of 7 complete');
            await expect(submit).toBeEnabled();
            await dialog.getByRole('button', { name: 'Clear all', exact: true }).click();
            await expect(dialog.locator('input[type=checkbox]:checked')).toHaveCount(0);
            await expect(submit).toBeDisabled();
            await markAll.click();
            await checkboxes.last().uncheck();
            await expect(progress).toHaveText('6 of 7 complete');
            await expect(submit).toBeDisabled();
            await expect(dialog.getByRole('heading', { name: 'End of Stream Checklist' })).toBeInViewport();
            await expect(submit).toBeInViewport();
            const bounds = await dialog.boundingBox();
            expect(bounds).not.toBeNull();
            expect(bounds!.height).toBeLessThanOrEqual(viewport.height - 16);
            expect(bounds!.width).toBeLessThanOrEqual(viewport.width - 16);
            expect(await checkboxes.first().evaluate(el => getComputedStyle(el).appearance)).not.toBe('none');
            await page.screenshot({ path: `tests/Browser/output/end-checklist-${viewport.width}.png` });
            await dialog.getByRole('button', { name: 'Cancel', exact: true }).click();
            await expect(dialog).toBeHidden();
        }
    });

    test('inventory search renders the current cost and selling price', async ({ page }) => {
        await login(page);
        const response = await page.goto('/admin/inventory-search', { waitUntil: 'domcontentloaded' });
        expect(response?.ok(), 'Inventory Search should render instead of returning a server error').toBeTruthy();
        await expect(page).toHaveURL(url => url.pathname === '/admin/inventory-search');
        const table = page.getByRole('region', { name: 'Inventory search results' }).getByRole('table');
        await expect(table.getByRole('columnheader', { name: 'Current Avg Cost', exact: true })).toBeVisible();
        await expect(table.getByRole('columnheader', { name: 'Target Selling Price', exact: true })).toBeVisible();
        await expect(table.locator('tbody tr').first().locator('td')).toHaveCount(6);
    });

    test('streamer report handbook displays the published annotated guide photos', async ({ page }) => {
        const data = fixtures();
        expect(data.streamer_email).toBeTruthy();
        await login(page, data.streamer_email!, 'demopassword');
        await visit(page, '/admin/help-guides?article=page.end-of-stream');

        const manual = page.locator('#vx-manual');
        const article = manual.locator('article[data-print-active="yes"]');
        await expect(article.getByRole('heading', { name: 'Show report', exact: true })).toBeVisible();
        for (const [name, count] of [
            ['ops-streamer-report-guide', 3],
            ['ops-streamer-unlisted-item-guide', 4],
        ] as const) {
            const figure = article.locator('figure').filter({ has: page.locator(`img[src$="/${name}.png"]`) });
            const image = figure.locator('img');
            await image.scrollIntoViewIfNeeded();
            await expect.poll(() => image.evaluate((element: HTMLImageElement) => element.naturalWidth)).toBeGreaterThan(0);
            await expect(figure.locator('.vx-doc-legend li')).toHaveCount(count);
        }

        const unlisted = article.locator('figure').filter({ has: page.locator('img[src$="/ops-streamer-unlisted-item-guide.png"]') });
        await unlisted.locator('a').click();
        const viewer = manual.locator('dialog[open]');
        await expect(viewer).toBeVisible();
        await expect(viewer.locator('.vx-doc-marker')).toHaveCount(4);
        await viewer.getByRole('button', { name: 'Actual size' }).click();
        await expect(viewer.getByRole('button', { name: 'Fit image' })).toHaveAttribute('aria-pressed', 'true');
        await expect(viewer.locator('.vx-doc-image-stage')).toHaveClass(/is-actual/);
        await viewer.getByRole('button', { name: 'Fit image' }).click();
        await expect(viewer.getByRole('button', { name: 'Actual size' })).toHaveAttribute('aria-pressed', 'false');
        await page.keyboard.press('Escape');
        await expect(viewer).toHaveCount(0);
        await expect(unlisted.locator('a')).toBeFocused();
    });

    test('streamer documentation and workflow references', async ({ page }) => {
        const data = fixtures();
        expect(data.streamer_email, 'Seeded streamer account is required').toBeTruthy();
        await login(page, data.streamer_email!, 'demopassword');

        await visit(page, '/admin');
        await expect(page.locator('.fi-main')).toBeVisible();
        await shot(page, 'ops-streamer-dashboard');

        await visit(page, '/admin/help-guides?article=page.my-dashboard');
        const manual = page.locator('#vx-manual');
        await expect(manual).toBeVisible();
        await expect(manual.getByText('Streamer guides & workflows', { exact: true })).toBeVisible();
        await expect(manual.getByRole('heading', { name: 'Your dashboard', exact: true })).toBeVisible();
        await expect(manual.getByText('Setting up payroll', { exact: true })).toHaveCount(0);
        await shot(page, 'ops-streamer-manual');

        await visit(page, '/admin/end-of-stream?showId=' + data.streamer_show_id);
        await expect(page).toHaveURL(url => url.pathname === '/admin/end-of-stream');
        await expect(page.locator('.fi-main')).toBeVisible();
        await expect(page.getByText(/Show Report:/).first()).toBeVisible();
        await shot(page, 'ops-streamer-report');

        await page.setViewportSize({ width: 390, height: 844 });
        await visit(page, '/admin/help-guides?article=page.end-of-stream');
        await expect(manual.getByRole('heading', { name: 'Show report', exact: true })).toBeVisible();
        expect(await page.evaluate(() => document.documentElement.scrollWidth)).toBeLessThanOrEqual(391);
        await page.screenshot({ path: 'tests/Browser/output/streamer-manual-mobile.png', fullPage: true });
    });

    test('shows and admin review', async ({ page }) => {
        const data = fixtures();
        await login(page);

        await visit(page, '/admin/shows');
        await shot(page, 'ops-shows-command-center');

        await visit(page, `/admin/shows/${data.show_id}`);
        await expect(page.getByRole('heading', { name: 'Financial reconciliation' })).toBeVisible();
        await shot(page, 'ops-show-workspace');

        // StreamerLogResource registers its edit workspace at /{record}, not /{record}/edit.
        await visit(page, `/admin/streamer-logs/${data.review_log_id}`);
        await expect(page.locator('[data-vx-page="report-review"]')).toBeVisible();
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
        await expect(page.locator('[data-vx-page="pay-run"]')).toBeVisible();
        await shot(page, 'ops-pay-run-workspace');
    });
});
