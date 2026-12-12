/**
 * Playwright globalTeardown: terminates all process groups and cleans scratch state.
 */

import { teardownE2eEnvironment } from './wp-env.mjs';

export default async function globalTeardown() {
	await teardownE2eEnvironment();
}
