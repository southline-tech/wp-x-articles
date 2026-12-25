import type { Page } from '@playwright/test';

const ADMIN_USER = process.env.WPXA_E2E_USER || 'admin';
const ADMIN_PASS = process.env.WPXA_E2E_PASS || 'password';

const nonceCache = new WeakMap<Page, { rest: string; ajax: string }>();

/**
 * Log in to wp-admin (Playground default credentials).
 */
export async function loginAdmin( page: Page ): Promise<void> {
	await page.goto( '/wp-login.php', { waitUntil: 'domcontentloaded' } );
	if ( page.url().includes( 'wp-admin' ) && ! page.url().includes( 'wp-login.php' ) ) {
		return;
	}
	const loginField = page.locator( '#user_login' );
	if ( await loginField.count() ) {
		await loginField.fill( ADMIN_USER );
		await page.fill( '#user_pass', ADMIN_PASS );
		await Promise.all( [
			page.waitForURL( /wp-admin/, { timeout: 60_000 } ),
			page.click( '#wp-submit' ),
		] );
	}
	nonceCache.delete( page );
}

/**
 * Fetch REST + admin-ajax nonces from an authenticated admin screen.
 */
export async function ensureNonces( page: Page, force = false ): Promise<{ rest: string; ajax: string }> {
	if ( ! force ) {
		const cached = nonceCache.get( page );
		if ( cached?.rest && cached?.ajax ) {
			return cached;
		}
	}

	await page.goto( '/wp-admin/options-general.php?page=wpxa-settings', {
		waitUntil: 'domcontentloaded',
	} );

	const nonces = await page.evaluate( () => {
		const w = window as unknown as {
			wpApiSettings?: { nonce?: string };
			wpxaMock?: { nonce?: string };
		};
		let rest = w.wpApiSettings?.nonce || '';
		if ( ! rest ) {
			const html = document.documentElement.innerHTML;
			const match = html.match( /wpApiSettings\s*=\s*\{[^}]*"nonce"\s*:\s*"([^"]+)"/ );
			rest = match?.[ 1 ] || '';
		}
		const ajax = w.wpxaMock?.nonce || '';
		return { rest, ajax };
	} );

	if ( ! nonces.rest ) {
		throw new Error( 'Could not obtain WP REST nonce' );
	}
	if ( ! nonces.ajax ) {
		throw new Error( 'Could not obtain wpxaMock ajax nonce (is the mock mu-plugin loaded?)' );
	}

	nonceCache.set( page, nonces );
	return nonces;
}

/**
 * Authenticated JSON request using the page's cookie jar + X-WP-Nonce.
 */
export async function wpJson<T = unknown>(
	page: Page,
	method: 'GET' | 'POST' | 'PUT' | 'DELETE',
	apiPath: string,
	body?: unknown
): Promise<{ status: number; data: T; raw: string }> {
	const { rest } = await ensureNonces( page );
	const headers: Record<string, string> = {
		'X-WP-Nonce': rest,
		Accept: 'application/json',
	};
	const options: Parameters<Page['request']['fetch']>[1] = {
		method,
		headers,
	};
	if ( method !== 'GET' ) {
		headers['Content-Type'] = 'application/json';
		options.data = body === undefined ? {} : body;
	}
	// Playground uses plain permalinks; `/wp-json/...` often falls through to the
	// homepage HTML. Prefer `?rest_route=` which works with empty permalink_structure.
	let fetchPath = apiPath.startsWith( '/' ) ? apiPath : `/${ apiPath }`;
	if ( fetchPath.startsWith( '/wp-json/' ) ) {
		const route = fetchPath.slice( '/wp-json'.length ); // keep leading /
		fetchPath = `/?rest_route=${ encodeURIComponent( route ) }`;
	}
	const res = await page.request.fetch( fetchPath, options );
	const raw = await res.text();
	let data: T;
	try {
		data = JSON.parse( raw ) as T;
	} catch {
		data = {} as T;
	}
	return { status: res.status(), data, raw };
}

/**
 * Call the mock control plane via admin-ajax (more reliable than REST in Playground).
 */
export async function mockAjax<T = unknown>(
	page: Page,
	cmd: string,
	extra: Record<string, string> = {}
): Promise<T> {
	const { ajax } = await ensureNonces( page );
	const res = await page.request.post( '/wp-admin/admin-ajax.php', {
		form: {
			action: 'wpxa_mock',
			cmd,
			nonce: ajax,
			...extra,
		},
	} );
	const raw = await res.text();
	let parsed: { success?: boolean; data?: T };
	try {
		parsed = JSON.parse( raw );
	} catch {
		throw new Error( `mockAjax ${ cmd } non-JSON (${ res.status() }): ${ raw.slice( 0, 300 ) }` );
	}
	if ( ! parsed.success ) {
		throw new Error( `mockAjax ${ cmd } failed: ${ raw.slice( 0, 500 ) }` );
	}
	return parsed.data as T;
}
