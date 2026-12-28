import { defineConfig } from '@playwright/test';
export default defineConfig({
    testDir: './tests/Browser',
    testMatch: ['handbook-screenshot.spec.ts', 'mobile-add-show-selector.spec.ts'],
    timeout: 75000,
    use: {
        baseURL: 'http://127.0.0.1:8000',
        browserName: 'webkit',
        viewport: { width: 390, height: 844 },
        isMobile: true,
        hasTouch: true,
        screenshot: 'on',
        video: 'off',
    },
    outputDir: 'tests/Browser/output',
});
