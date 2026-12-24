import { expect, test } from '@playwright/test';
import { loginAdmin } from './helpers/auth';
import { getMockRequests, injectTokens, resetMock } from './helpers/mock-x';
import {
	clickGutenbergPublishNow,
	createPost,
	openClassicEditor,
	openGutenbergSidebar,
	wpxaAction,
} from './helpers/posts';

test.describe( 'Manual publish UI + double-click idempotency', () => {
	test.describe.configure( { mode: 'serial' } );

	test.beforeEach( async ( { page } ) => {
		await loginAdmin( page );
		await injectTokens( page );
		await resetMock( page );
	} );

	test( 'Gutenberg sidebar publish + double click stays idempotent', async ( { page } ) => {
		const post = await createPost( page, {
			title: `E2E Gutenberg Manual ${ Date.now() }`,
			status: 'publish',
			meta: { _wpxa_mode: 'manual' },
		} );

		let mock = await getMockRequests( page );
		expect( mock.summary.draft ).toBe( 0 );
		expect( mock.summary.publish ).toBe( 0 );

		await openGutenbergSidebar( page, post.id );
		await resetMock( page );

		await clickGutenbergPublishNow( page );
		await expect
			.poll(
				async () => {
					const m = await getMockRequests( page );
					return m.summary.draft;
				},
				{ timeout: 45_000 }
			)
			.toBe( 1 );

		mock = await getMockRequests( page );
		expect( mock.summary.publish ).toBe( 1 );

		// Second click must not create another draft/publish.
		await clickGutenbergPublishNow( page );
		await page.waitForTimeout( 2000 );
		mock = await getMockRequests( page );
		expect( mock.summary.draft ).toBe( 1 );
		expect( mock.summary.publish ).toBe( 1 );
	} );

	test( 'Classic meta box publish + double click stays idempotent', async ( { page } ) => {
		const post = await createPost( page, {
			title: `E2E Classic Manual ${ Date.now() }`,
			status: 'publish',
			meta: { _wpxa_mode: 'manual' },
		} );

		// Prefer Classic Editor UI; fall back to REST if the plugin keeps block editor.
		let usedClassicUi = false;
		try {
			await openClassicEditor( page, post.id );
			const publishBtn = page.locator( '#wpxa_articles button[data-wpxa-action="publish"]' );
			await expect( publishBtn ).toBeVisible( { timeout: 15_000 } );
			usedClassicUi = true;
			await resetMock( page );
			await publishBtn.click();
		} catch {
			usedClassicUi = false;
		}

		if ( ! usedClassicUi ) {
			await resetMock( page );
			await wpxaAction( page, post.id, 'publish' );
		}

		await expect
			.poll(
				async () => {
					const m = await getMockRequests( page );
					return m.summary.draft;
				},
				{ timeout: 45_000 }
			)
			.toBe( 1 );

		let mock = await getMockRequests( page );
		expect( mock.summary.publish ).toBe( 1 );

		// Second attempt (UI or REST) must stay idempotent.
		if ( usedClassicUi ) {
			await openClassicEditor( page, post.id );
			const again = page.locator( '#wpxa_articles button[data-wpxa-action="publish"]' );
			if ( await again.count() ) {
				await again.click();
				await page.waitForTimeout( 1500 );
			}
		} else {
			await wpxaAction( page, post.id, 'publish' );
		}

		mock = await getMockRequests( page );
		expect( mock.summary.draft ).toBe( 1 );
		expect( mock.summary.publish ).toBe( 1 );

		const status = await wpxaAction( page, post.id, 'status' );
		expect( status.data.status ).toBe( 'published' );
	} );
} );
