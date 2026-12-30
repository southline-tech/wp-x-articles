import { expect, test } from '@playwright/test';
import { loginAdmin } from './helpers/auth';
import { clearTokens, getMockRequests, resetMock, simulateOAuthConnect } from './helpers/mock-x';
import { openSettingsTab, saveSettings } from './helpers/posts';

test.describe( 'Settings + simulated OAuth connect', () => {
	test.describe.configure( { mode: 'serial' } );

	test( 'saves credentials and connects via mocked OAuth callback', async ( {
		page,
		baseURL,
	} ) => {
		await loginAdmin( page );
		await clearTokens( page );
		await resetMock( page );

		await openSettingsTab( page, 'connection' );
		await expect( page.getByRole( 'heading', { name: 'RadianceLux Article Publisher for X' } ) ).toBeVisible();
		await expect( page.locator( '#wpxa_default_mode' ) ).toHaveCount( 0 );

		await page.fill( '#wpxa_client_id', 'e2e-client-id-saved' );
		await page.fill( '#wpxa_client_secret', 'e2e-secret-saved' );
		await saveSettings( page );

		await openSettingsTab( page, 'publishing' );
		await expect( page.locator( '#wpxa_default_mode' ) ).toBeVisible();
		await page.selectOption( '#wpxa_default_mode', 'manual' );
		await page.locator( 'input[name="wpxa_settings[crosslink_enabled]"]' ).check();
		await saveSettings( page );

		await openSettingsTab( page, 'connection' );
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
		await openSettingsTab( page, 'connection' );
		const connected = await page.getByText( /Connected as @/ ).count();
		test.skip( ! connected, 'Requires prior OAuth connect in this suite' );

		await resetMock( page );
		await page.getByRole( 'link', { name: 'Test connection' } ).click();
		await page.waitForURL( /wpxa_status=tested/, { timeout: 20_000 } );
		const mock = await getMockRequests( page );
		expect( mock.summary.users_me ).toBe( 1 );
	} );

	test( 'tabs isolate content and upgrade has no Save button', async ( { page } ) => {
		await loginAdmin( page );

		await openSettingsTab( page, 'connection' );
		await expect( page.locator( '#wpxa_client_id' ) ).toBeVisible();
		await expect( page.locator( '#wpxa_default_mode' ) ).toHaveCount( 0 );
		await expect( page.getByRole( 'button', { name: 'Save settings' } ) ).toBeVisible();

		await openSettingsTab( page, 'publishing' );
		await expect( page.locator( '#wpxa_default_mode' ) ).toBeVisible();
		await expect( page.locator( '#wpxa_client_id' ) ).toHaveCount( 0 );
		await expect(
			page.locator( 'input[name="wpxa_settings[post_types][]"][value="attachment"]' )
		).toHaveCount( 0 );

		await openSettingsTab( page, 'upgrade' );
		await expect( page.getByRole( 'heading', { name: 'Upgrade to Pro' } ) ).toBeVisible();
		await expect( page.getByRole( 'button', { name: 'Save settings' } ) ).toHaveCount( 0 );
		await expect( page.getByRole( 'cell', { name: 'Optional +$10/mo' } ) ).toBeVisible();
		await expect( page.getByRole( 'link', { name: 'View Pro pricing' } ) ).toBeVisible();
	} );

	test( 'legacy options-general URL redirects to top-level menu', async ( { page } ) => {
		await loginAdmin( page );
		await page.goto( '/wp-admin/options-general.php?page=wpxa-settings&tab=publishing', {
			waitUntil: 'domcontentloaded',
		} );
		await expect( page ).toHaveURL( /admin\.php\?.*page=wpxa-settings/ );
		await expect( page ).toHaveURL( /tab=publishing/ );
		await expect( page.locator( '#wpxa_default_mode' ) ).toBeVisible();
	} );
} );
