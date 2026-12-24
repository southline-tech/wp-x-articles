import { expect, test } from '@playwright/test';
import { loginAdmin } from './helpers/auth';
import { clearTokens, getMockRequests, resetMock, simulateOAuthConnect } from './helpers/mock-x';

test.describe( 'Settings + simulated OAuth connect', () => {
	test.describe.configure( { mode: 'serial' } );

	test( 'saves credentials and connects via mocked OAuth callback', async ( {
		page,
		baseURL,
	} ) => {
		await loginAdmin( page );
		await clearTokens( page );
		await resetMock( page );

		await page.goto( '/wp-admin/options-general.php?page=wpxa-settings', {
			waitUntil: 'domcontentloaded',
		} );
		await expect( page.getByRole( 'heading', { name: 'X Articles Publisher' } ) ).toBeVisible();

		await page.fill( '#wpxa_client_id', 'e2e-client-id-saved' );
		await page.fill( '#wpxa_client_secret', 'e2e-secret-saved' );
		await page.selectOption( '#wpxa_default_mode', 'manual' );
		await page.locator( 'input[name="wpxa_settings[crosslink_enabled]"]' ).check();
		await page.getByRole( 'button', { name: 'Save settings' } ).click();
		await page.waitForSelector( '.notice-success, .updated', { timeout: 15_000 } );

		await page.goto( '/wp-admin/options-general.php?page=wpxa-settings', {
			waitUntil: 'domcontentloaded',
		} );
		await expect( page.locator( '#wpxa_client_id' ) ).toHaveValue( 'e2e-client-id-saved' );
		await expect( page.locator( '#wpxa_client_secret' ) ).toHaveValue( '********' );
		await expect( page.getByText( 'Not connected' ) ).toBeVisible();

		await resetMock( page );
		await simulateOAuthConnect( page, baseURL || 'http://127.0.0.1:9400' );
		await expect( page.getByText( 'Connected as @wpxa_e2e' ).first() ).toBeVisible( {
			timeout: 20_000,
		} );

		const mock = await getMockRequests( page );
		expect( mock.summary.token ).toBeGreaterThanOrEqual( 1 );
		expect( mock.summary.users_me ).toBeGreaterThanOrEqual( 1 );
		// Ensure no secrets leaked into the inspectable log.
		const blob = JSON.stringify( mock.requests );
		expect( blob ).not.toContain( 'e2e-secret-saved' );
		expect( blob ).not.toContain( 'mock-access-token' );
	} );

	test( 'Test connection hits GET /2/users/me through the mock', async ( { page } ) => {
		await loginAdmin( page );
		await page.goto( '/wp-admin/options-general.php?page=wpxa-settings', {
			waitUntil: 'domcontentloaded',
		} );
		const connected = await page.getByText( /Connected as @/ ).count();
		test.skip( ! connected, 'Requires prior OAuth connect in this suite' );

		await resetMock( page );
		await page.getByRole( 'link', { name: 'Test connection' } ).click();
		await page.waitForURL( /wpxa_status=tested/, { timeout: 20_000 } );
		const mock = await getMockRequests( page );
		expect( mock.summary.users_me ).toBe( 1 );
	} );
} );
