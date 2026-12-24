import { defineConfig, devices } from '@playwright/test';

/**
 * Skeleton Playwright config. Full E2E coverage lands in Issue #4.
 * Point baseURL at a running Playground (`npm run wp:start`).
 */
export default defineConfig({
	testDir: './e2e',
	fullyParallel: false,
	forbidOnly: !!process.env.CI,
	retries: process.env.CI ? 1 : 0,
	workers: 1,
	reporter: 'list',
	use: {
		baseURL: process.env.WPXA_E2E_BASE_URL || 'http://127.0.0.1:9400',
		trace: 'on-first-retry',
	},
	projects: [
		{
			name: 'chromium',
			use: { ...devices['Desktop Chrome'] },
		},
	],
});
