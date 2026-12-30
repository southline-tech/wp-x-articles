import { expect, test } from '@playwright/test';
import { loginAdmin } from './helpers/auth';
import { getMockRequests, resetMock } from './helpers/mock-x';

test.describe( 'RadianceLux Article Publisher for X smoke', () => {
	test( 'settings page is reachable when authenticated', async ( { page } ) => {
		await loginAdmin( page );
		await page.goto( '/wp-admin/admin.php?page=wpxa-settings' );
		await expect( page.getByRole( 'heading', { name: 'RadianceLux Article Publisher for X' } ) ).toBeVisible();
		await expect( page.getByText( /third-party|X API|api\.x\.com/i ) ).toBeVisible();
		await expect( page.locator( '#adminmenu' ).getByText( 'RadianceLux', { exact: true } ) ).toBeVisible();
	} );

	test( 'plugins list includes Settings and Upgrade links', async ( { page } ) => {
		await loginAdmin( page );
		await page.goto( '/wp-admin/plugins.php', { waitUntil: 'domcontentloaded' } );
		const row = page.locator(
			'tr[data-slug="radiancelux-article-publisher-for-x"], tr.active[data-plugin*="radiancelux-article-publisher-for-x"]'
		).first();
		const scope = ( await row.count() ) ? row : page.locator( 'body' );
		await expect( scope.getByRole( 'link', { name: 'Settings' } ).first() ).toBeVisible();
		const upgrade = scope.getByRole( 'link', { name: 'Upgrade to Pro' } ).first();
		await expect( upgrade ).toBeVisible();
		await expect( upgrade ).toHaveAttribute( 'href', /xarticles\.pub\/#pricing/ );
		await expect( upgrade ).toHaveAttribute( 'target', '_blank' );
	} );

	test( 'mock control plane is available via admin-ajax', async ( { page } ) => {
		await loginAdmin( page );
		await resetMock( page );
		const data = await getMockRequests( page );
		expect( data.summary.total ).toBe( 0 );
	} );
} );
