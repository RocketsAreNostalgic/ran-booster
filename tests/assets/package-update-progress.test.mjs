import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster-packages.js', import.meta.url),
	'utf8'
);

function loadInitPackageUpdateProgress() {
	const start = source.indexOf('\tfunction initPackageUpdateProgress(');
	assert.notEqual(start, -1, 'initPackageUpdateProgress must exist.');
	let depth = 0;
	for (
		let index = source.indexOf('{', start);
		index < source.length;
		index++
	) {
		if (source[index] === '{') {
			depth += 1;
		} else if (source[index] === '}') {
			depth -= 1;
			if (depth === 0) {
				return Function(
					'__',
					'sprintf',
					`"use strict"; return (${source.slice(start, index + 1)});`
				)(
					(msg) => msg,
					(tpl, ...args) => {
						let i = 0;
						return tpl.replace(/%(?:\d+\$)?[ds]/g, () =>
							String(args[i++])
						);
					}
				);
			}
		}
	}
	throw new Error('initPackageUpdateProgress is incomplete.');
}

test('initPackageUpdateProgress ignores poll items whose attempt reference does not match the tracked row', async () => {
	const expectedReference = 'a'.repeat(32);
	const wrongReference = 'b'.repeat(32);
	const rowAttrs = new Map([
		['data-attempt-id', '42'],
		['data-attempt-reference', expectedReference],
		['data-attempt-state', 'queued'],
		['data-package-source', 'branch'],
	]);
	const badge = { textContent: 'Queued' };
	const row = {
		isConnected: true,
		getAttribute: (name) => rowAttrs.get(name) ?? null,
		setAttribute: (name, value) => rowAttrs.set(name, String(value)),
		removeAttribute: (name) => rowAttrs.delete(name),
		querySelector: (sel) =>
			sel === '[data-ran-booster-activity-badge]' ? badge : null,
		querySelectorAll: () => [],
	};

	const pollPayloads = [
		{
			success: true,
			data: {
				items: {
					42: {
						attempt_id: 42,
						reference: wrongReference,
						state: 'succeeded',
						label: 'Updated',
						tone: 'ok',
					},
				},
			},
		},
		{
			success: true,
			data: {
				items: {
					42: {
						attempt_id: 42,
						reference: expectedReference,
						state: 'succeeded',
						label: 'Updated',
						tone: 'ok',
					},
				},
			},
		},
	];
	let scheduledPoll = null;
	const badgeUpdates = [];

	globalThis.document = {
		visibilityState: 'visible',
		addEventListener() {},
		removeEventListener() {},
		dispatchEvent() {},
		querySelector: () => null,
		querySelectorAll: (sel) =>
			sel.includes('data-ran-booster-package-progress') ? [row] : [],
	};
	globalThis.window = {
		CustomEvent: class {
			constructor(type, init) {
				this.type = type;
				this.detail = init?.detail;
			}
		},
		URLSearchParams,
		setTimeout(fn) {
			scheduledPoll = fn;
			return 1;
		},
		clearTimeout() {},
		fetch: async () => ({
			ok: true,
			json: async () => pollPayloads.shift(),
		}),
		ranBoosterBadge: {
			update(_el, label, intent) {
				badgeUpdates.push({ label, intent });
			},
		},
		ranBoosterPackageProgress: {
			ajaxUrl: 'https://example.test/wp-admin/admin-ajax.php',
			action: 'ran_booster_package_update_progress',
			nonce: 'test-nonce',
			packageType: 'plugin',
		},
	};

	try {
		const init = loadInitPackageUpdateProgress();
		init();
		assert.equal(typeof scheduledPoll, 'function');

		// Poll 1: mismatched reference MUST be ignored (state stays queued, no badge update).
		await scheduledPoll();
		assert.equal(row.getAttribute('data-attempt-state'), 'queued');
		assert.deepEqual(badgeUpdates, []);

		// Poll 2: matching reference completes the tracked row.
		await scheduledPoll();
		assert.equal(row.getAttribute('data-attempt-state'), 'succeeded');
		assert.equal(badgeUpdates.length, 1);
		assert.equal(badgeUpdates[0].label, 'Deployment: Succeeded');
		assert.equal(badgeUpdates[0].intent, 'stable');
	} finally {
		delete globalThis.document;
		delete globalThis.window;
	}
});
