import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const packageRuntime = fs.readFileSync(
	new URL('../../node_modules/htmx.org/dist/htmx.min.js', import.meta.url)
);
const packageLicense = fs.readFileSync(
	new URL('../../node_modules/htmx.org/LICENSE', import.meta.url)
);
const bundledRuntime = fs.readFileSync(
	new URL('../../assets/lib/htmx/htmx.min.js', import.meta.url)
);
const bundledLicense = fs.readFileSync(
	new URL('../../assets/lib/htmx/LICENSE', import.meta.url)
);
const boosterScript = fs.readFileSync(
	new URL('../../assets/ran-booster.js', import.meta.url),
	'utf8'
);

function runBoosterScript(htmx) {
	let readyCallback = null;
	const document = {
		readyState: 'loading',
		getElementById: () => null,
		querySelector: () => null,
		querySelectorAll: () => [],
		addEventListener() {},
	};
	const window = {
		wp: {
			domReady(callback) {
				readyCallback = callback;
			},
		},
		addEventListener() {},
	};
	const sandbox = { document, window };
	if (htmx !== undefined) {
		sandbox.htmx = htmx;
		window.htmx = htmx;
	}
	vm.runInNewContext(boosterScript, sandbox, {
		filename: 'assets/ran-booster.js',
	});
	return () => readyCallback?.();
}

test('bundled HTMX runtime and license match the pinned package', () => {
	assert.deepEqual(bundledRuntime, packageRuntime);
	assert.deepEqual(bundledLicense, packageLicense);
});

test('ran-booster.js unconditionally disables HTMX eval and inline script execution', () => {
	const htmx = {
		config: {
			allowEval: true,
			allowScriptTags: true,
			refreshOnHistoryMiss: false,
		},
	};

	const runDomReady = runBoosterScript(htmx);

	assert.equal(htmx.config.allowEval, false);
	assert.equal(htmx.config.allowScriptTags, false);
	assert.equal(htmx.config.refreshOnHistoryMiss, false);

	assert.doesNotThrow(runDomReady);
	assert.equal(htmx.config.allowEval, false);
	assert.equal(htmx.config.allowScriptTags, false);
	assert.equal(htmx.config.refreshOnHistoryMiss, false);
});

test('ran-booster.js safely no-ops HTMX hardening when htmx is absent', () => {
	assert.doesNotThrow(() => {
		const runDomReady = runBoosterScript(undefined);
		runDomReady();
	});
	assert.doesNotThrow(() => {
		const runDomReady = runBoosterScript(null);
		runDomReady();
	});
});
