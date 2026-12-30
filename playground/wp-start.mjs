#!/usr/bin/env node
/**
 * Interactive WordPress Playground sandbox for manual QA.
 *
 * WPXA_BLUEPRINT=plugin  → plugin-only blueprint (default for interactive)
 * WPXA_BLUEPRINT=kh      → plugin + kh-author-suite v1.1.0 + Blocksy
 */
import { spawn } from 'node:child_process';
import { playgroundCliArgs, playgroundNodeArgv, resolveBlueprintPath } from './wp-cli-args.mjs';

if ( ! process.env.WPXA_BLUEPRINT ) {
	process.env.WPXA_BLUEPRINT = 'plugin';
}

const bin = process.execPath;
const args = playgroundNodeArgv();

console.log( 'Starting WordPress Playground (PHP 8.2, SQLite, RadianceLux Article Publisher for X)…' );
console.log( 'Blueprint:', resolveBlueprintPath() );
console.log( 'Mount:', playgroundCliArgs().find( ( a ) => a.startsWith( '--mount=' ) ) );

const child = spawn( bin, args, {
	stdio: 'inherit',
	env: { ...process.env },
} );

child.on( 'exit', ( code ) => process.exit( code ?? 0 ) );
