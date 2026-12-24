import { expect, test } from '@playwright/test';
import { loginAdmin } from './helpers/auth';
import { getMockRequests, injectTokens, resetMock } from './helpers/mock-x';
import { createPost, updatePost, wpxaAction } from './helpers/posts';

test.describe( 'Publish + idempotency', () => {
	test.describe.configure( { mode: 'serial' } );

	test.beforeEach( async ( { page } ) => {
		await loginAdmin( page );
		await injectTokens( page );
		await resetMock( page );
	} );

	test( 'publish post records draft + publish once; update records nothing', async ( {
		page,
	} ) => {
		const post = await createPost( page, {
			title: `E2E Publish ${ Date.now() }`,
			status: 'publish',
			meta: { _wpxa_mode: 'publish' },
		} );
		expect( post.id ).toBeGreaterThan( 0 );

		const afterPublish = await getMockRequests( page );
		expect( afterPublish.summary.draft ).toBe( 1 );
		expect( afterPublish.summary.publish ).toBe( 1 );

		const status = await wpxaAction( page, post.id, 'status' );
		expect( status.data.status ).toBe( 'published' );
		expect( status.data.article_id ).toBeTruthy();

		await resetMock( page );
		await updatePost( page, post.id, {
			content: '<!-- wp:paragraph --><p>Updated body — must not re-publish.</p><!-- /wp:paragraph -->',
		} );

		const afterUpdate = await getMockRequests( page );
		expect( afterUpdate.summary.draft ).toBe( 0 );
		expect( afterUpdate.summary.publish ).toBe( 0 );
		expect( afterUpdate.summary.total ).toBe( 0 );
	} );

	test( 'draft mode creates X draft only', async ( { page } ) => {
		await createPost( page, {
			title: `E2E Draft Mode ${ Date.now() }`,
			status: 'publish',
			meta: { _wpxa_mode: 'draft' },
		} );
		const mock = await getMockRequests( page );
		expect( mock.summary.draft ).toBe( 1 );
		expect( mock.summary.publish ).toBe( 0 );
	} );

	test( 'skip mode sends nothing', async ( { page } ) => {
		await createPost( page, {
			title: `E2E Skip Mode ${ Date.now() }`,
			status: 'publish',
			meta: { _wpxa_mode: 'skip' },
		} );
		const mock = await getMockRequests( page );
		expect( mock.summary.draft ).toBe( 0 );
		expect( mock.summary.publish ).toBe( 0 );
		expect( mock.summary.total ).toBe( 0 );
	} );

	test( 'scheduled future post publishes to X when it goes live', async ( { page } ) => {
		const future = new Date( Date.now() + 60 * 60 * 1000 )
			.toISOString()
			.slice( 0, 19 )
			.replace( 'T', ' ' );
		const post = await createPost( page, {
			title: `E2E Scheduled ${ Date.now() }`,
			status: 'future',
			date: future,
			meta: { _wpxa_mode: 'publish' },
		} );
		let mock = await getMockRequests( page );
		expect( mock.summary.draft ).toBe( 0 );
		expect( mock.summary.publish ).toBe( 0 );

		await resetMock( page );
		await updatePost( page, post.id, {
			status: 'publish',
			meta: { _wpxa_mode: 'publish' },
		} );

		mock = await getMockRequests( page );
		expect( mock.summary.draft ).toBe( 1 );
		expect( mock.summary.publish ).toBe( 1 );
	} );
} );
