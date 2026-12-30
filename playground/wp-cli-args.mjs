import path from 'node:path';
import { fileURLToPath } from 'node:url';

const repoRoot = path.resolve( path.dirname( fileURLToPath( import.meta.url ) ), '..' );
const mountTarget = `${ repoRoot }:/wordpress/wp-content/plugins/radiancelux-article-publisher-for-x`;

const playgroundCliEntry = path.join(
	repoRoot,
	'node_modules',
	'@wp-playground',
	'cli',
	'wp-playground.js'
);

/**
 * Resolve which blueprint to use.
 * Default for E2E/CI is the KH-compatible blueprint (covers all acceptance criteria).
 * Set WPXA_BLUEPRINT=plugin for the plugin-only sandbox.
 */
export const resolveBlueprintPath = () => {
	const which = ( process.env.WPXA_BLUEPRINT || 'kh' ).toLowerCase();
	const file =
		which === 'plugin' || which === 'only' || which === 'plugin-only'
			? 'blueprint.json'
			: 'blueprint.kh.json';
	return path.join( repoRoot, 'playground', file );
};

export const playgroundCliArgs = () => [
	'server',
	`--blueprint=${ resolveBlueprintPath() }`,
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
