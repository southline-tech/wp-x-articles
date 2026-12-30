import { defineConfig, devices } from '@playwright/test';

const baseURL =
	process.env.PLAYGROUND_URL ||
	process.env.WPXA_E2E_BASE_URL ||
	'http://127.0.0.1:9400';

/**
 * Playwright config for WordPress Playground + mocked X API E2E.
 * webServer boots `@wp-playground/cli` with the KH blueprint by default.
 */
export default defineConfig( {
	globalSetup: './e2e/global-setup.ts',
	testDir: './e2e',
	fullyParallel: false,
	forbidOnly: !! process.env.CI,
	retries: process.env.CI ? 1 : 0,
	workers: 1,
	reporter: [
		[ 'list' ],
		[ 'html', { open: 'never', outputFolder: 'playwright-report' } ],
	],
	outputDir: 'test-results',
	timeout: 180_000,
	expect: { timeout: 20_000 },
	use: {
		baseURL,
		trace: 'on-first-retry',
		screenshot: 'only-on-failure',
	},
	projects: [
		{
			name: 'chromium',
			use: { ...devices[ 'Desktop Chrome' ], viewport: { width: 1400, height: 900 } },
		},
	],
	webServer: {
		command: 'node playground/wp-server.mjs',
		// Prefer a static asset over `/` or `/wp-login.php`. WP 7.x / Playground
		// auto-login can 302-loop those paths and stall Playwright's health check.
		url: `${ baseURL.replace( /\/$/, '' ) }/wp-includes/js/jquery/jquery.min.js`,
		reuseExistingServer: ! process.env.CI,
		timeout: 300_000,
		stdout: 'pipe',
		stderr: 'pipe',
	},
} );
