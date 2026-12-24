import type { Page } from '@playwright/test';
import { mockAjax, wpJson } from './auth';

export type MockSummary = {
	token: number;
	draft: number;
	publish: number;
	tweet: number;
	media: number;
	users_me: number;
	other: number;
	total: number;
};

export type MockRequestsResponse = {
	count: number;
	requests: Array<{ method: string; url: string; path: string; body?: string }>;
	summary: MockSummary;
};

/**
 * Reset mock request log and one-shot error config.
 */
export async function resetMock( page: Page ): Promise<void> {
	await mockAjax( page, 'reset' );
}

/**
 * Read recorded X API requests + summary counts.
 */
export async function getMockRequests( page: Page ): Promise<MockRequestsResponse> {
	return mockAjax<MockRequestsResponse>( page, 'requests' );
}

/**
 * Patch mock config (error simulation, ids, etc.).
 */
export async function setMockConfig( page: Page, patch: Record<string, unknown> ): Promise<void> {
	await mockAjax( page, 'config', { config: JSON.stringify( patch ) } );
}

/**
 * Inject encrypted tokens so the plugin is "connected" without a browser IdP.
 */
export async function injectTokens( page: Page ): Promise<string> {
	const data = await mockAjax<{ ok?: boolean; username?: string }>( page, 'inject-tokens' );
	if ( ! data?.ok && ! data?.username ) {
		const res = await wpJson<{ ok: boolean; username: string }>(
			page,
			'POST',
			'/wp-json/wpxa-mock/v1/inject-tokens',
			{}
		);
		if ( res.status >= 400 || ! res.data?.ok ) {
			throw new Error( `inject-tokens failed: ${ res.status } ${ res.raw.slice( 0, 300 ) }` );
		}
		return res.data.username;
	}
	return String( data.username || 'wpxa_e2e' );
}

/**
 * Clear stored OAuth tokens (for settings connect tests).
 */
export async function clearTokens( page: Page ): Promise<void> {
	await mockAjax( page, 'clear-tokens' );
}

/**
 * Simulated OAuth: capture authorize navigation, abort external IdP, complete callback locally.
 */
export async function simulateOAuthConnect( page: Page, baseURL: string ): Promise<void> {
	let authorizeUrl = '';

	await page.route( 'https://x.com/**', async ( route ) => {
		authorizeUrl = route.request().url();
		await route.fulfill( {
			status: 200,
			contentType: 'text/html',
			body: '<!doctype html><html><body>mock-x-authorize</body></html>',
		} );
	} );

	await page.getByRole( 'link', { name: 'Connect to X' } ).click();
	await page.waitForURL( /x\.com|mock-x-authorize|oauth2\/authorize/, { timeout: 30_000 } );

	if ( ! authorizeUrl ) {
		authorizeUrl = page.url();
	}
	const state = new URL( authorizeUrl ).searchParams.get( 'state' ) || '';
	const callback =
		`${ baseURL.replace( /\/$/, '' ) }/wp-admin/admin-post.php` +
		`?action=wpxa_oauth_callback&code=e2e-mock-auth-code&state=${ encodeURIComponent( state ) }`;

	await page.unroute( 'https://x.com/**' ).catch( () => undefined );
	await page.goto( callback, { waitUntil: 'domcontentloaded' } );
}
