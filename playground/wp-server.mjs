#!/usr/bin/env node
/**
 * Headless Playground server for Playwright (prints base URL, handles SIGTERM).
 *
 * Spawns `@wp-playground/cli` in its own process group so SIGTERM/SIGINT from
 * Playwright's webServer teardown can kill the whole tree (CLI + PHP workers).
 * Force-kills after a short grace period so CI never hangs on shutdown.
 */
import { spawn } from 'node:child_process';
import { playgroundNodeArgv, resolveBlueprintPath } from './wp-cli-args.mjs';

const port = process.env.PLAYGROUND_PORT || process.env.WPXA_E2E_PORT || '9400';
const baseURL = process.env.PLAYGROUND_URL || process.env.WPXA_E2E_BASE_URL || `http://127.0.0.1:${port}`;

const bin = process.execPath;
const args = playgroundNodeArgv( [ `--port=${port}` ] );

let child;
let shuttingDown = false;
const FORCE_KILL_MS = 8_000;

/**
 * @param {NodeJS.Signals | number} signal
 */
function killTree( signal ) {
	if ( ! child || ! child.pid ) {
		return;
	}
	try {
		// Negative PID = process group (spawned with detached: true).
		process.kill( -child.pid, signal );
	} catch {
		try {
			child.kill( signal );
		} catch {
			// Already gone.
		}
	}
}

/**
 * @param {NodeJS.Signals} signal
 */
function shutdown( signal ) {
	if ( shuttingDown ) {
		return;
	}
	shuttingDown = true;
	killTree( signal );
	setTimeout( () => {
		killTree( 'SIGKILL' );
		process.exit( 0 );
	}, FORCE_KILL_MS ).unref();
}

process.on( 'SIGINT', () => shutdown( 'SIGINT' ) );
process.on( 'SIGTERM', () => shutdown( 'SIGTERM' ) );

console.error( 'WPXA Playground blueprint:', resolveBlueprintPath() );

child = spawn( bin, args, {
	stdio: [ 'ignore', 'pipe', 'pipe' ],
	env: { ...process.env },
	detached: process.platform !== 'win32',
} );

const readyPatterns = [ /Finished running the blueprint/i, /WordPress is running on/i ];
let announced = false;

function onData( chunk ) {
	const text = chunk.toString();
	process.stderr.write( text );
	if ( ! announced && readyPatterns.some( ( re ) => re.test( text ) ) ) {
		announced = true;
		process.stdout.write( `PLAYGROUND_READY ${ baseURL }\n` );
	}
}

child.stdout.on( 'data', onData );
child.stderr.on( 'data', onData );

child.on( 'exit', ( code ) => {
	if ( ! shuttingDown ) {
		process.exit( code ?? 1 );
	}
	process.exit( 0 );
} );

child.on( 'error', ( err ) => {
	console.error( 'WPXA Playground failed to start:', err );
	process.exit( 1 );
} );

// Fallback readiness for CI when logs differ.
setTimeout( () => {
	if ( ! announced ) {
		announced = true;
		process.stdout.write( `PLAYGROUND_READY ${ baseURL }\n` );
	}
}, 180_000 );
