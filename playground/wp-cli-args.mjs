import path from 'node:path';
import { fileURLToPath } from 'node:url';

const repoRoot = path.resolve( path.dirname( fileURLToPath( import.meta.url ) ), '..' );
const blueprint = path.join( repoRoot, 'playground', 'blueprint.json' );
const mountTarget = `${ repoRoot }:/wordpress/wp-content/plugins/wp-x-articles`;

const playgroundCliEntry = path.join(
	repoRoot,
	'node_modules',
	'@wp-playground',
	'cli',
	'wp-playground.js'
);

export const playgroundCliArgs = () => [
	'server',
	`--blueprint=${ blueprint }`,
	`--mount=${ mountTarget }`,
	'--blueprint-may-read-adjacent-files',
	'--php=8.2',
];

/** argv for `node …/wp-playground.js` (matches package-lock, not @latest). */
export const playgroundNodeArgv = ( extra = [] ) => [
	playgroundCliEntry,
	...playgroundCliArgs(),
	...extra,
];

export const repoRootPath = repoRoot;
