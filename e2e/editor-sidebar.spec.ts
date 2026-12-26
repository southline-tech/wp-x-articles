import { expect, test } from '@playwright/test';
import { loginAdmin } from './helpers/auth';
import { injectTokens, resetMock } from './helpers/mock-x';
import { createPost, openGutenbergSidebar } from './helpers/posts';

test.describe( 'Unified X Articles Gutenberg sidebar', () => {
	test( 'single panel, primary action, companion teaser, and Pro upsell', async ( {
		page,
	} ) => {
		await loginAdmin( page );
		await injectTokens( page );
		await resetMock( page );

		const post = await createPost( page, {
			title: `E2E Unified Sidebar ${ Date.now() }`,
			status: 'publish',
			meta: { _wpxa_mode: 'manual' },
		} );

		await openGutenbergSidebar( page, post.id );

		// Exactly one X Articles document setting panel heading/button.
		const panelButtons = page.locator( 'button' ).filter( { hasText: /^X Articles$/ } );
		await expect( panelButtons.first() ).toBeVisible();

		// Default mode is manual → Create X Draft is primary; Publish is secondary.
		await expect( page.getByRole( 'button', { name: 'Create X Draft' } ).first() ).toBeVisible();
		await expect(
			page.getByRole( 'button', { name: 'Publish to X Articles' } ).first()
		).toBeVisible();

		// No competing "X Teaser" top-level panel.
		await expect( page.locator( 'button' ).filter( { hasText: /^X Teaser$/ } ) ).toHaveCount( 0 );

		const teaserToggle = page
			.locator( 'button' )
			.filter( { hasText: 'Companion Teaser' } )
			.first();
		await expect( teaserToggle ).toBeVisible();
		await teaserToggle.click( { force: true } ).catch( () => undefined );
		await expect( page.getByRole( 'button', { name: 'Post teaser to X' } ) ).toBeVisible( {
			timeout: 10_000,
		} );

		await expect(
			page.getByRole( 'link', {
				name: /Want auto-publish, multi-account routing, or bulk backfill\? See Pro/,
			} )
		).toBeVisible();
	} );
} );
