import { expect, test } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import { loginAdmin } from './helpers/auth';
import { getMockRequests, injectTokens, resetMock, setMockConfig } from './helpers/mock-x';
import { createPost, updatePost, wpxaAction } from './helpers/posts';

type SeedUrls = {
	hasKh?: string;
	khStandaloneId?: number;
	khTocId?: number;
	khChapterId?: number;
};

function loadSeed(): SeedUrls {
	const file = path.join( process.cwd(), 'playground', 'seed-urls.json' );
	return JSON.parse( fs.readFileSync( file, 'utf8' ) ) as SeedUrls;
}

test.describe( 'KH Author Suite compatibility', () => {
	test.describe.configure( { mode: 'serial' } );

	test.beforeEach( async ( { page } ) => {
		const seed = loadSeed();
		test.skip( seed.hasKh !== '1', 'KH Author Suite not installed in this Playground blueprint' );
		await loginAdmin( page );
		await injectTokens( page );
		await resetMock( page );

		// Ensure kh_short_story is enabled for publishing.
		const settingsPage = await page.goto( '/wp-admin/options-general.php?page=wpxa-settings', {
			waitUntil: 'domcontentloaded',
		} );
		expect( settingsPage?.ok() ).toBeTruthy();
		const khBox = page.locator( 'input[name="wpxa_settings[post_types][]"][value="kh_short_story"]' );
		if ( await khBox.count() ) {
			await khBox.check();
			await page.getByRole( 'button', { name: 'Save settings' } ).click();
			await page.waitForSelector( '.notice-success, .updated', { timeout: 15_000 } );
		}
		await resetMock( page );
	} );

	test( 'standalone story publishes to X', async ( { page } ) => {
		const seed = loadSeed();
		const id =
			seed.khStandaloneId ||
			(
				await createPost( page, {
					title: `E2E KH Standalone ${ Date.now() }`,
					type: 'kh_short_story',
					status: 'draft',
					meta: { _wpxa_mode: 'publish' },
				} )
			).id;

		await updatePost( page, id, {
			status: 'publish',
			meta: { _wpxa_mode: 'publish' },
		} );

		const mock = await getMockRequests( page );
		expect( mock.summary.draft ).toBe( 1 );
		expect( mock.summary.publish ).toBe( 1 );

		const status = await wpxaAction( page, id, 'status' );
		expect( status.data.status ).toBe( 'published' );
	} );

	test( 'chapter publishes; TOC parent skipped by default', async ( { page } ) => {
		const seed = loadSeed();
		let tocId = seed.khTocId;
		let chapterId = seed.khChapterId;

		if ( ! tocId || ! chapterId ) {
			const toc = await createPost( page, {
				title: `E2E KH TOC ${ Date.now() }`,
				type: 'kh_short_story',
				status: 'draft',
				meta: { _wpxa_mode: '' },
			} );
			tocId = toc.id;
			const chapter = await createPost( page, {
				title: `E2E KH Chapter ${ Date.now() }`,
				type: 'kh_short_story',
				status: 'draft',
				parent: tocId,
				meta: { _wpxa_mode: 'publish' },
			} );
			chapterId = chapter.id;
		}

		await resetMock( page );

		// Publish chapter first — eligible like a normal post.
		await updatePost( page, chapterId, {
			status: 'publish',
			meta: { _wpxa_mode: 'publish' },
		} );
		let mock = await getMockRequests( page );
		expect( mock.summary.draft ).toBe( 1 );
		expect( mock.summary.publish ).toBe( 1 );

		await resetMock( page );

		// With default_mode=publish and per-post inherit, TOC parents are skipped by default.
		await page.goto( '/wp-admin/options-general.php?page=wpxa-settings', {
			waitUntil: 'domcontentloaded',
		} );
		await page.selectOption( '#wpxa_default_mode', 'publish' );
		await page.getByRole( 'button', { name: 'Save settings' } ).click();
		await page.waitForSelector( '.notice-success, .updated', { timeout: 15_000 } );

		await resetMock( page );
		await updatePost( page, tocId, {
			status: 'publish',
			meta: { _wpxa_mode: '' },
		} );
		mock = await getMockRequests( page );
		expect( mock.summary.draft ).toBe( 0 );
		expect( mock.summary.publish ).toBe( 0 );

		const tocStatus = await wpxaAction( page, tocId, 'status' );
		expect( tocStatus.data.status ).toBe( 'skipped' );

		// Settings page exposes KH TOC opt-in checkbox.
		await page.goto( '/wp-admin/options-general.php?page=wpxa-settings' );
		await expect(
			page.locator( 'input[name="wpxa_settings[kh_publish_toc_parents]"]' )
		).toBeVisible();

		// Restore safer default for later tests.
		await page.selectOption( '#wpxa_default_mode', 'manual' );
		await page.getByRole( 'button', { name: 'Save settings' } ).click();
		await page.waitForSelector( '.notice-success, .updated', { timeout: 15_000 } );
	} );

	test( 'mock can simulate 429 Retry-After without live network', async ( { page } ) => {
		await resetMock( page );
		await setMockConfig( page, {
			next_status: 429,
			fail_path: '/2/articles/draft',
			next_headers: { 'retry-after': '12' },
		} );

		const post = await createPost( page, {
			title: `E2E 429 ${ Date.now() }`,
			status: 'publish',
			meta: { _wpxa_mode: 'publish' },
		} );
		const status = await wpxaAction( page, post.id, 'status' );
		expect( status.data.status ).toBe( 'failed' );
		const mock = await getMockRequests( page );
		expect( mock.summary.draft ).toBe( 1 );
		expect( mock.summary.publish ).toBe( 0 );
	} );
} );
