import fs from 'node:fs';
import path from 'node:path';

/**
 * Wait until Playground seed finished and the settings page is reachable.
 */
export default async function globalSetup(): Promise<void> {
	const base = (
		process.env.PLAYGROUND_URL ||
		process.env.WPXA_E2E_BASE_URL ||
		'http://127.0.0.1:9400'
	).replace( /\/$/, '' );
	const deadline = Date.now() + 300_000;
	const seedUrls = path.join( process.cwd(), 'playground', 'seed-urls.json' );

	while ( Date.now() < deadline ) {
		try {
			// Playground auto-login can 302-loop /wp-login.php when fetch follows
			// redirects; treat a non-followed 2xx/3xx as "server is up".
			const res = await fetch( `${ base }/wp-login.php`, { redirect: 'manual' } );
			if ( res.status >= 200 && res.status < 400 ) {
				// Seed writes seed-urls.json into the mounted plugin tree.
				if ( fs.existsSync( seedUrls ) ) {
					const raw = fs.readFileSync( seedUrls, 'utf8' );
					const parsed = JSON.parse( raw ) as { settings?: string };
					if ( parsed.settings ) {
						return;
					}
				}
			}
		} catch {
			// Playground still booting.
		}
		await new Promise( ( r ) => setTimeout( r, 1500 ) );
	}

	throw new Error( 'WordPress Playground seed did not become ready in time' );
}
