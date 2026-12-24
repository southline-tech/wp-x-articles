import { expect, test } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import { loginAdmin } from './helpers/auth';

type SeedUrls = {
	crosslinkPostUrl?: string;
	crosslinkPostId?: number;
};

function loadSeed(): SeedUrls {
	const file = path.join( process.cwd(), 'playground', 'seed-urls.json' );
	return JSON.parse( fs.readFileSync( file, 'utf8' ) ) as SeedUrls;
}

test.describe( 'Cross-link block + shortcode', () => {
	test( 'renders shortcode, block, and dark e-reader theme link', async ( { page } ) => {
		await loginAdmin( page );
		const seed = loadSeed();
		expect( seed.crosslinkPostUrl || seed.crosslinkPostId ).toBeTruthy();
		const url = seed.crosslinkPostUrl || `/?p=${ seed.crosslinkPostId }`;

		await page.goto( url, { waitUntil: 'domcontentloaded' } );
		const links = page.locator( '.wpxa-crosslink a.wpxa-crosslink__link' );
		await expect( links.first() ).toBeVisible();
		const count = await links.count();
		expect( count ).toBeGreaterThanOrEqual( 2 );

		const href = await links.first().getAttribute( 'href' );
		expect( href ).toContain( 'x.com/i/article/' );

		const darkShell = page.locator( '.kh-ereader[data-theme="dark"] .wpxa-crosslink' );
		await expect( darkShell ).toBeVisible();
		await expect( darkShell.locator( 'a' ) ).toContainText( /Discuss in dark mode|Read & Discuss on X/ );

		// CSS custom properties resolve for dark theme (hex or computed rgb).
		const accent = await darkShell.evaluate( ( el ) => {
			const styles = getComputedStyle( el );
			return (
				styles.getPropertyValue( '--wpxa-accent' ).trim() ||
				styles.borderLeftColor ||
				''
			);
		} );
		expect( accent.toLowerCase() ).toMatch( /#f08a8a|240,\s*138,\s*138|f08a8a/i );
	} );
} );
