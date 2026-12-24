import { test, expect } from '@playwright/test';

/**
 * Placeholder smoke test. Issue #4 expands Playground + mocked X API coverage.
 * Skipped by default until a Playground server is running.
 */
test.describe('WP X Articles smoke', () => {
	test.skip( !process.env.WPXA_E2E_BASE_URL, 'Set WPXA_E2E_BASE_URL to run against Playground' );

	test( 'settings page is reachable when authenticated', async ( { page } ) => {
		await page.goto( '/wp-admin/options-general.php?page=wpxa-settings' );
		await expect( page.getByRole( 'heading', { name: 'WP X Articles' } ) ).toBeVisible();
	} );
} );
