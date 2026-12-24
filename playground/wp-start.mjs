#!/usr/bin/env node
/**
 * Interactive WordPress Playground sandbox for manual QA.
 */
import { spawn } from 'node:child_process';
import { playgroundCliArgs, playgroundNodeArgv } from './wp-cli-args.mjs';

const bin = process.execPath;
const args = playgroundNodeArgv();

console.log( 'Starting WordPress Playground (PHP 8.2, SQLite, WP X Articles)…' );
console.log( 'Mount:', playgroundCliArgs().find( ( a ) => a.startsWith( '--mount=' ) ) );

const child = spawn( bin, args, {
	stdio: 'inherit',
	env: { ...process.env },
} );

child.on( 'exit', ( code ) => process.exit( code ?? 0 ) );
