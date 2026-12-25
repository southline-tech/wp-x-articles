import { expect, test } from '@playwright/test';
import { loginAdmin } from './helpers/auth';
import { getMockRequests, injectTokens, resetMock, setMockConfig } from './helpers/mock-x';
import { createPost, openGutenbergSidebar, setFeaturedImage, wpxaAction } from './helpers/posts';

test.describe( 'Cover notices + draft retry + no dirty Undo after draft', () => {
	test.describe.configure( { mode: 'serial' } );

	test.beforeEach( async ( { page } ) => {
		await loginAdmin( page );
		await injectTokens( page );
		await resetMock( page );
	} );

	test( 'draft REST response includes notices/cover flags and force retry works', async ( {
		page,
	} ) => {
		const post = await createPost( page, {
			title: `E2E Cover Notices ${ Date.now() }`,
			status: 'publish',
			meta: { _wpxa_mode: 'manual' },
		} );

		await resetMock( page );
		const draft = await wpxaAction( page, post.id, 'draft' );
		expect( draft.status, `draft raw: ${ draft.raw.slice( 0, 400 ) }` ).toBe( 200 );
		expect( draft.data.ok, `draft raw: ${ draft.raw.slice( 0, 400 ) }` ).toBeTruthy();
		expect( draft.data ).toHaveProperty( 'notices' );
		expect( Array.isArray( draft.data.notices ) ).toBe( true );
		expect( draft.data ).toHaveProperty( 'cover_expected' );
		expect( draft.data ).toHaveProperty( 'cover_attached' );
		expect( draft.data.status ).toBe( 'draft_created' );

		const articleId = String( draft.data.article_id || '' );
		expect( articleId ).toMatch( /^\d+$/ );

		let mock = await getMockRequests( page );
		expect( mock.summary.draft ).toBe( 1 );

		// Without force, second draft is skipped (no new X API draft call).
		const skipped = await wpxaAction( page, post.id, 'draft' );
		expect( skipped.status ).toBe( 200 );
		expect( skipped.data.skipped ).toBeTruthy();
		expect( skipped.data.reason ).toBe( 'draft_exists' );
		mock = await getMockRequests( page );
		expect( mock.summary.draft ).toBe( 1 );

		// Force clears the stored draft link and creates a fresh draft (second X API call).
		const forced = await wpxaAction( page, post.id, 'draft', { force: true } );
		expect( forced.status ).toBe( 200 );
		expect( forced.data.ok ).toBeTruthy();
		expect( forced.data.skipped ).toBeFalsy();
		expect( forced.data.status ).toBe( 'draft_created' );
		expect( String( forced.data.article_id || '' ) ).toMatch( /^\d+$/ );
		mock = await getMockRequests( page );
		expect( mock.summary.draft ).toBe( 2 );
	} );

	test( 'Create X Draft does not enable Undo / dirty the post', async ( { page } ) => {
		const post = await createPost( page, {
			title: `E2E Dirty State ${ Date.now() }`,
			status: 'publish',
			meta: { _wpxa_mode: 'manual' },
		} );

		await openGutenbergSidebar( page, post.id );
		await resetMock( page );

		const undoBefore = page.locator(
			'button[aria-label="Undo"], button.editor-history__undo'
		);
		const wasDisabled =
			( await undoBefore.count() ) === 0 ||
			( await undoBefore.first().isDisabled().catch( () => true ) );

		const draftBtn = page.getByRole( 'button', { name: /Create X Draft/i } );
		await expect( draftBtn ).toBeVisible( { timeout: 30_000 } );
		await draftBtn.click();

		await expect
			.poll(
				async () => {
					const status = await wpxaAction( page, post.id, 'status' );
					return String( status.data.status || '' );
				},
				{ timeout: 45_000 }
			)
			.toBe( 'draft_created' );

		await expect( page.locator( '.wpxa-status-badge' ) ).toContainText( /Draft created/i, {
			timeout: 15_000,
		} );

		await expect(
			page.getByRole( 'button', { name: /Reset & create new X draft/i } )
		).toBeVisible( { timeout: 10_000 } );

		if ( wasDisabled && ( await undoBefore.count() ) ) {
			await expect( undoBefore.first() ).toBeDisabled( { timeout: 5_000 } );
		}

		const dirty = await page.evaluate( () => {
			const sel = (
				window as unknown as {
					wp?: {
						data?: {
							select: ( s: string ) => { isEditedPostDirty?: () => boolean };
						};
					};
				}
			).wp?.data?.select;
			if ( ! sel ) {
				return null;
			}
			const editor = sel( 'core/editor' );
			return editor && typeof editor.isEditedPostDirty === 'function'
				? editor.isEditedPostDirty()
				: null;
		} );
		if ( dirty !== null ) {
			expect( dirty ).toBe( false );
		}
	} );

	test( 'missing-cover draft shows one warning notice (not REST message + warning)', async ( {
		page,
	} ) => {
		const post = await createPost( page, {
			title: `E2E Cover Dedupe ${ Date.now() }`,
			status: 'publish',
			meta: { _wpxa_mode: 'manual' },
		} );

		await setFeaturedImage( page, post.id );
		await resetMock( page );
		await setMockConfig( page, {
			fail_path: '/2/media/upload',
			next_status: 500,
		} );

		const draft = await wpxaAction( page, post.id, 'draft' );
		expect( draft.status, `draft raw: ${ draft.raw.slice( 0, 400 ) }` ).toBe( 200 );
		expect( draft.data.ok ).toBeTruthy();
		expect( draft.data.cover_expected ).toBe( true );
		expect( draft.data.cover_attached ).toBe( false );
		expect( String( draft.data.message || '' ) ).toMatch( /without cover image/i );

		// Load editor from saved meta (cover warning on draft_created without cover).
		await openGutenbergSidebar( page, post.id );

		await expect( page.locator( '.wpxa-cover-warning' ) ).toBeVisible( { timeout: 15_000 } );
		await expect( page.locator( '.wpxa-cover-warning' ) ).toContainText(
			/without cover image/i
		);

		// Exactly one warning notice in the X Articles panel — not REST message + cover warning.
		const panel = page.locator( '.wpxa-editor-panel' ).first();
		const warnings = panel.locator( '.components-notice.is-warning' );
		await expect( warnings ).toHaveCount( 1 );

		// Fresh create via UI with cover still failing: still a single warning (no REST duplicate).
		await resetMock( page );
		await setMockConfig( page, {
			fail_path: '/2/media/upload',
			next_status: 500,
		} );
		page.once( 'dialog', ( dialog ) => dialog.accept() );
		await page.getByRole( 'button', { name: /Reset & create new X draft/i } ).click();

		await expect( page.locator( '.wpxa-cover-warning' ) ).toBeVisible( { timeout: 30_000 } );
		await expect( panel.locator( '.components-notice.is-warning' ) ).toHaveCount( 1 );
		await expect( panel.locator( '.components-notice.is-success' ) ).toHaveCount( 0 );
	} );
} );
