/**
 * Playwright globalSetup: bootstraps the disposable WordPress + MySQL + stub stack.
 */

import { bootstrapE2eEnvironment } from './wp-env.mjs';

export default async function globalSetup() {
	const state = await bootstrapE2eEnvironment();
	const parts = Object.entries(state.timings || {})
		.map(([key, ms]) => `${key}=${(ms / 1000).toFixed(2)}s`)
		.join(' ');
	process.stdout.write(
		`[ran-e2e] Ready (${state.mode}) at ${state.baseUrl} (${parts})\n`
	);
}
