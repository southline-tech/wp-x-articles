import { expect, test } from '@playwright/test';
import { loginAdmin, mockAjax } from './helpers/auth';
import { getMockRequests, injectTokens, resetMock } from './helpers/mock-x';
import { createPost, openGutenbergSidebar } from './helpers/posts';

async function postTeaser(
	page: import( '@playwright/test' ).Page,
	postId: number,
	body: { text?: string; attach_image?: boolean; confirm?: boolean }
): Promise<{ ok: boolean; status: number; data: Record<string, unknown> }> {
	try {
		const data = await mockAjax<Record<string, unknown>>( page, 'teaser-post', {
			id: String( postId ),
			text: body.text || '',
			attach_image: body.attach_image ? '1' : '',
			confirm: body.confirm ? '1' : '',
		} );
		return { ok: true, status: 200, data };
	} catch ( err ) {
		const message = err instanceof Error ? err.message : String( err );
		const match = message.match( /"code"\s*:\s*"([^"]+)"/ );
		const code = match?.[ 1 ] || '';
		const statusMatch = message.match( /\b(409|400|401|500)\b/ );
		return {
			ok: false,
			status: statusMatch ? Number( statusMatch[ 1 ] ) : 400,
			data: { code, message },
		};
	}
}

async function getTeaser(
	page: import( '@playwright/test' ).Page,
	postId: number
): Promise<Record<string, unknown>> {
	return mockAjax<Record<string, unknown>>( page, 'teaser-preview', {
		id: String( postId ),
	} );
}

test.describe( 'X Teaser (mocked X API)', () => {
	test.describe.configure( { mode: 'serial' } );

	test.beforeEach( async ( { page } ) => {
		await loginAdmin( page );
		await injectTokens( page );
		await resetMock( page );
	} );

	test( 'posts a teaser via REST against the mock and stores meta', async ( { page } ) => {
		const post = await createPost( page, {
			title: `E2E Teaser ${ Date.now() }`,
			status: 'publish',
			content: '<!-- wp:paragraph --><p>Teaser body paragraph.</p><!-- /wp:paragraph -->',
			meta: { _wpxa_mode: 'manual' },
		} );

		const preview = await getTeaser( page, post.id );
		expect( String( preview.text || '' ) ).toContain( 'E2E Teaser' );
		expect( Number( preview.weighted_length ) ).toBeGreaterThan( 0 );
		expect( preview.already_posted ).toBe( false );

		await resetMock( page );
		const posted = await postTeaser( page, post.id, {
			text: String( preview.text || '' ),
			attach_image: false,
			confirm: false,
		} );
		expect( posted.ok ).toBe( true );
		expect( posted.data.ok ).toBe( true );
		expect( String( posted.data.teaser_post_id || '' ) ).not.toBe( '' );
		expect( String( posted.data.teaser_url || '' ) ).toContain( '/status/' );

		const mock = await getMockRequests( page );
		expect( mock.summary.tweet ).toBe( 1 );

		const again = await getTeaser( page, post.id );
		expect( again.already_posted ).toBe( true );
	} );

	test( 'duplicate teaser requires confirmation', async ( { page } ) => {
		const post = await createPost( page, {
			title: `E2E Teaser Dup ${ Date.now() }`,
			status: 'publish',
			meta: { _wpxa_mode: 'manual' },
		} );

		const first = await postTeaser( page, post.id, {
			text: `First teaser ${ Date.now() } https://example.test/a`,
			confirm: false,
		} );
		expect( first.ok ).toBe( true );

		await resetMock( page );
		const blocked = await postTeaser( page, post.id, {
			text: `Second teaser ${ Date.now() } https://example.test/b`,
			confirm: false,
		} );
		expect( blocked.ok ).toBe( false );
		expect( blocked.data.code ).toBe( 'wpxa_teaser_already_posted' );

		let mock = await getMockRequests( page );
		expect( mock.summary.tweet || 0 ).toBe( 0 );

		const confirmed = await postTeaser( page, post.id, {
			text: `Second teaser confirmed ${ Date.now() } https://example.test/c`,
			confirm: true,
		} );
		expect( confirmed.ok ).toBe( true );
		expect( confirmed.data.ok ).toBe( true );

		mock = await getMockRequests( page );
		expect( mock.summary.tweet ).toBe( 1 );
	} );

	test( 'Gutenberg teaser panel exposes Post teaser to X control', async ( { page } ) => {
		const post = await createPost( page, {
			title: `E2E Teaser UI ${ Date.now() }`,
			status: 'publish',
			meta: { _wpxa_mode: 'manual' },
		} );

		await openGutenbergSidebar( page, post.id );

		const teaserToggle = page
			.locator( 'button' )
			.filter( { hasText: 'Companion Teaser' } )
			.first();
		await teaserToggle.waitFor( { state: 'visible', timeout: 30_000 } );
		for ( let attempt = 0; attempt < 3; attempt++ ) {
			const btn = page.getByRole( 'button', { name: 'Post teaser to X' } );
			if ( await btn.isVisible().catch( () => false ) ) {
				break;
			}
			await teaserToggle.click( { force: true } ).catch( () => undefined );
			await page.waitForTimeout( 400 );
		}

		const postBtn = page.getByRole( 'button', { name: 'Post teaser to X' } );
		await expect( postBtn ).toBeVisible();
		// WP Button-with-href may expose as link or button depending on version.
		await expect(
			page
				.getByRole( 'link', { name: 'Open in X' } )
				.or( page.getByRole( 'button', { name: 'Open in X' } ) )
		).toBeVisible();

		await resetMock( page );

		// Auto-accept a duplicate-confirm dialog if one appears; first post should not need it.
		page.once( 'dialog', async ( dialog ) => {
			await dialog.accept().catch( () => undefined );
		} );

		// Fail fast if the editor never fires the teaser REST call (avoid 45s poll hang).
		const waitTeaser = page.waitForResponse(
			( res ) =>
				res.request().method() === 'POST' &&
				( res.url().includes( '/teaser' ) || res.url().includes( 'teaser' ) ),
			{ timeout: 30_000 }
		);
		await postBtn.click();
		await waitTeaser;

		await expect
			.poll(
				async () => {
					const m = await getMockRequests( page );
					return m.summary.tweet || 0;
				},
				{ timeout: 30_000 }
			)
			.toBe( 1 );
	} );
} );
