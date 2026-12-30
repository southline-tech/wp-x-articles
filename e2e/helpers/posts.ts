import type { Page } from '@playwright/test';
import { mockAjax, wpJson } from './auth';

export type WpPost = {
	id: number;
	link?: string;
	status?: string;
	meta?: Record<string, string>;
};

/**
 * Create a post via the mock ajax helper (reliable in Playground; triggers Publisher).
 */
export async function createPost(
	page: Page,
	opts: {
		title: string;
		content?: string;
		status?: string;
		date?: string;
		type?: string;
		meta?: Record<string, string>;
		parent?: number;
	}
): Promise<WpPost> {
	const data = await mockAjax<WpPost>( page, 'create-post', {
		title: opts.title,
		content:
			opts.content ||
			'<!-- wp:paragraph --><p>E2E body for RadianceLux Article Publisher for X.</p><!-- /wp:paragraph -->',
		status: opts.status || 'draft',
		type: opts.type || 'post',
		date: opts.date || '',
		parent: opts.parent ? String( opts.parent ) : '0',
		meta: JSON.stringify( opts.meta || {} ),
	} );
	if ( ! data?.id ) {
		throw new Error( `createPost returned no id: ${ JSON.stringify( data ) }` );
	}
	return data;
}

/**
 * Attach a featured image (1×1 PNG) so cover_expected is true for draft/cover tests.
 */
export async function setFeaturedImage( page: Page, postId: number ): Promise<number> {
	const data = await mockAjax<{ thumbnail_id?: number; cover_expected?: boolean }>(
		page,
		'set-thumbnail',
		{ id: String( postId ) }
	);
	if ( ! data?.thumbnail_id ) {
		throw new Error( `setFeaturedImage failed: ${ JSON.stringify( data ) }` );
	}
	return data.thumbnail_id;
}

/**
 * Update a post via the mock ajax helper.
 */
export async function updatePost(
	page: Page,
	id: number,
	patch: {
		status?: string;
		content?: string;
		meta?: Record<string, string>;
	}
): Promise<WpPost> {
	const data = await mockAjax<WpPost>( page, 'update-post', {
		id: String( id ),
		status: patch.status || '',
		content: patch.content || '',
		meta: patch.meta ? JSON.stringify( patch.meta ) : '',
	} );
	if ( ! data?.id ) {
		throw new Error( `updatePost returned no id: ${ JSON.stringify( data ) }` );
	}
	return data;
}

/**
 * Manual X Articles action via REST, with ajax fallback for status reads.
 */
export async function wpxaAction(
	page: Page,
	postId: number,
	action: 'publish' | 'draft' | 'publish-draft' | 'status',
	opts?: { force?: boolean }
): Promise<{ status: number; data: Record<string, unknown>; raw: string }> {
	if ( action === 'status' ) {
		const data = await mockAjax<Record<string, unknown>>( page, 'post-status', {
			id: String( postId ),
		} );
		return { status: 200, data, raw: JSON.stringify( data ) };
	}
	const body = opts?.force && action === 'draft' ? { force: true } : undefined;
	return wpJson( page, 'POST', `/wp-json/wpxa/v1/posts/${ postId }/${ action }`, body );
}

/**
 * Open Gutenberg editor for a post and reveal the X Articles sidebar panel.
 */
export async function openGutenbergSidebar( page: Page, postId: number ): Promise<void> {
	await page.goto( `/wp-admin/post.php?post=${ postId }&action=edit&block-editor=1`, {
		waitUntil: 'domcontentloaded',
	} );

	// Dismiss welcome / preference modals that intercept pointer events.
	for ( let i = 0; i < 5; i++ ) {
		const overlay = page.locator( '.components-modal__screen-overlay' );
		if ( ! ( await overlay.count() ) ) {
			break;
		}
		const dismiss = page
			.locator(
				'.components-modal__screen-overlay button[aria-label="Close"], .components-modal__screen-overlay button:has-text("Close"), .components-modal__screen-overlay button:has-text("Get started"), .components-modal__screen-overlay button:has-text("Done"), .components-modal__screen-overlay button:has-text("Skip")'
			)
			.first();
		if ( await dismiss.count() ) {
			await dismiss.click( { force: true } ).catch( () => undefined );
		} else {
			await page.keyboard.press( 'Escape' ).catch( () => undefined );
		}
		await page.waitForTimeout( 300 );
	}

	// Ensure document settings are open.
	const settingsBtn = page.locator( 'button[aria-label="Settings"]' ).first();
	if ( await settingsBtn.count() ) {
		const pressed = await settingsBtn.getAttribute( 'aria-pressed' );
		if ( pressed !== 'true' ) {
			await settingsBtn.click();
		}
	}

	// Open the X Articles panel if collapsed.
	const panelToggle = page
		.locator( 'button' )
		.filter( { hasText: /^X Articles$/ } )
		.first();
	await panelToggle.waitFor( { state: 'visible', timeout: 30_000 } );
	for ( let attempt = 0; attempt < 3; attempt++ ) {
		const actionBtn = page
			.getByRole( 'button', { name: /Publish to X Articles|Create X Draft/ } )
			.first();
		if ( await actionBtn.isVisible().catch( () => false ) ) {
			return;
		}
		await panelToggle.click( { force: true } ).catch( () => undefined );
		await page.waitForTimeout( 500 );
	}

	await page.waitForSelector( 'text=/Publish to X Articles|Create X Draft/', {
		timeout: 30_000,
	} );
}

/**
 * Click Publish to X Articles in the Gutenberg sidebar (primary or secondary).
 */
export async function clickGutenbergPublishNow( page: Page ): Promise<void> {
	const btn = page.getByRole( 'button', { name: 'Publish to X Articles' } ).first();
	await btn.click();
}

/**
 * Navigate to an X Articles settings tab.
 */
export async function openSettingsTab(
	page: Page,
	tab: 'connection' | 'publishing' | 'upgrade'
): Promise<void> {
	await page.goto( `/wp-admin/admin.php?page=wpxa-settings&tab=${ tab }`, {
		waitUntil: 'domcontentloaded',
	} );
}

/**
 * Click Save settings and wait for the Settings API success notice.
 */
export async function saveSettings( page: Page ): Promise<void> {
	await Promise.all( [
		page.waitForURL( /settings-updated=true/, { timeout: 20_000 } ),
		page.getByRole( 'button', { name: 'Save settings' } ).click(),
	] );
	await page.waitForSelector( '.notice-success, .updated', { timeout: 10_000 } );
}

/**
 * Open Classic Editor for a post (requires classic-editor plugin).
 */
export async function openClassicEditor( page: Page, postId: number ): Promise<void> {
	// Force Classic Editor plugin into replace mode for this session when possible.
	await mockAjax( page, 'config', {
		config: JSON.stringify( { _noop: true } ),
	} ).catch( () => undefined );
	await page.request.post( '/wp-admin/admin-ajax.php', {
		form: { action: 'heartbeat' },
	} ).catch( () => undefined );

	await page.goto(
		`/wp-admin/post.php?post=${ postId }&action=edit&classic-editor=1&classic-editor__forget=1`,
		{ waitUntil: 'domcontentloaded' }
	);
	await page.waitForSelector( '#wpxa_articles, #wpxa_mode', { timeout: 25_000 } );
}
