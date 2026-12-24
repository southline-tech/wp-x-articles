import { expect, test } from '@playwright/test';
import { loginAdmin } from './helpers/auth';
import { getMockRequests, resetMock } from './helpers/mock-x';

test.describe( 'X Articles Publisher smoke', () => {
	test( 'settings page is reachable when authenticated', async ( { page } ) => {
		await loginAdmin( page );
		await page.goto( '/wp-admin/options-general.php?page=wpxa-settings' );
		await expect( page.getByRole( 'heading', { name: 'X Articles Publisher' } ) ).toBeVisible();
		await expect( page.getByText( /third-party|X API|api\.x\.com/i ) ).toBeVisible();
	} );

	test( 'mock control plane is available via admin-ajax', async ( { page } ) => {
		await loginAdmin( page );
		await resetMock( page );
		const data = await getMockRequests( page );
		expect( data.summary.total ).toBe( 0 );
	} );
} );
