import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = fs.readFileSync(
	new URL('../../assets/native-update-error.js', import.meta.url),
	'utf8'
);

function jqueryHarness() {
	const handlers = new Map();
	const calls = [];
	const rowSelectors = [];
	const row = {
		addClass(value) {
			calls.push(['row.addClass', value]);
			return this;
		},
		find() {
			return message;
		},
		removeClass(value) {
			calls.push(['row.removeClass', value]);
			return this;
		},
	};
	const message = {
		addClass(value) {
			calls.push(['message.addClass', value]);
			return this;
		},
		attr(name, value) {
			calls.push(['message.attr', name, value]);
			return this;
		},
		find() {
			return this;
		},
		html(value) {
			calls.push(['message.html', value]);
			return this;
		},
		removeAttr(name) {
			calls.push(['message.removeAttr', name]);
			return this;
		},
		removeClass(value) {
			calls.push(['message.removeClass', value]);
			return this;
		},
	};
	const $ = (target) => ({
		on(event, callback) {
			for (const name of event.split(/\s+/)) {
				handlers.set(name, callback);
			}
			return this;
		},
		removeClass(value) {
			calls.push([target + '.removeClass', value]);
			return this;
		},
		trigger(event, value) {
			calls.push(['trigger', event, value]);
			return this;
		},
	});
	const original$ = $;
	const wrapped$ = (target) => {
		if ('string' === typeof target && target.startsWith('tr[data-')) {
			rowSelectors.push(target);
			return row;
		}
		return original$(target);
	};

	return { $: wrapped$, calls, handlers, rowSelectors };
}

test('native Plugin-table failure callback replaces only the WordPress default and keeps WordPress cleanup', () => {
	const harness = jqueryHarness();
	const speaks = [];
	const defaultError = () => {};
	globalThis.window = {
		pagenow: 'plugins',
		wp: {
			a11y: { speak: (...args) => speaks.push(args) },
			i18n: {
				__: (text, domain) => {
					assert.equal(domain, 'ran-booster');
					return text;
				},
				_x: (text, context, domain) => {
					assert.equal(context, 'plugin');
					assert.equal(domain, 'ran-booster');
					return text;
				},
				sprintf: (text, value) => text.replace('%s', value),
			},
			updates: {
				isValidResponse: () => true,
				maybeHandleCredentialError: () => false,
				updatePluginError: defaultError,
			},
		},
	};
	globalThis.document = {};
	globalThis.jQuery = harness.$;

	try {
		vm.runInNewContext(source, {
			document: globalThis.document,
			jQuery: globalThis.jQuery,
			window: globalThis.window,
		});
		const args = { error: defaultError };
		harness.handlers.get('wp-plugin-updating')({}, args);
		assert.notEqual(args.error, defaultError);
		const response = {
			errorMessage: 'The update failed.',
			plugin: 'example/example.php',
			pluginName: 'Example',
		};
		args.error(response);
		assert.deepEqual(speaks, [
			['Update failed: The update failed.', 'assertive'],
		]);
		assert.deepEqual(harness.calls, [
			['row.removeClass', 'is-enqueued'],
			['message.removeClass', 'updating-message notice-warning'],
			['message.addClass', 'notice-error'],
			['message.html', 'Update failed: The update failed.'],
			['message.attr', 'aria-label', 'Example update failed.'],
			['#wp-admin-bar-updates.removeClass', 'spin'],
			['trigger', 'wp-plugin-update-error', response],
		]);
	} finally {
		delete globalThis.document;
		delete globalThis.jQuery;
		delete globalThis.window;
	}
});

test('native failure callback preserves custom callbacks and routes only Plugin tables', () => {
	const harness = jqueryHarness();
	const customError = () => {};
	globalThis.window = {
		pagenow: 'plugin-install',
		wp: { updates: { updatePluginError: () => {} } },
	};
	globalThis.document = {};
	globalThis.jQuery = harness.$;

	try {
		vm.runInNewContext(source, {
			document: globalThis.document,
			jQuery: globalThis.jQuery,
			window: globalThis.window,
		});
		const customArgs = { error: customError };
		harness.handlers.get('wp-plugin-updating')({}, customArgs);
		assert.equal(customArgs.error, customError);
		globalThis.window.pagenow = 'plugins-network';
		const defaultArgs = {
			error: globalThis.window.wp.updates.updatePluginError,
		};
		harness.handlers.get('wp-plugin-updating')({}, defaultArgs);
		assert.notEqual(
			defaultArgs.error,
			globalThis.window.wp.updates.updatePluginError
		);
	} finally {
		delete globalThis.document;
		delete globalThis.jQuery;
		delete globalThis.window;
	}
});

test('native failure callback leaves malformed and credential responses to WordPress', () => {
	const harness = jqueryHarness();
	let validates = 0;
	let credentials = 0;
	const defaultError = () => {};
	globalThis.window = {
		pagenow: 'plugins',
		wp: {
			updates: {
				isValidResponse: () => {
					validates++;
					return 1 !== validates;
				},
				maybeHandleCredentialError: () => {
					credentials++;
					return true;
				},
				updatePluginError: defaultError,
			},
		},
	};
	globalThis.document = {};
	globalThis.jQuery = harness.$;

	try {
		vm.runInNewContext(source, {
			document: globalThis.document,
			jQuery: globalThis.jQuery,
			window: globalThis.window,
		});
		const args = { error: defaultError };
		harness.handlers.get('wp-plugin-updating')({}, args);
		args.error({ errorMessage: 'Credentials required.' });
		args.error('malformed response');
		assert.equal(credentials, 1);
		assert.equal(validates, 2);
		assert.deepEqual(harness.calls, []);
	} finally {
		delete globalThis.document;
		delete globalThis.jQuery;
		delete globalThis.window;
	}
});

test('native failure callback uses the WordPress slug fallback and ignores an absent default callback', () => {
	const harness = jqueryHarness();
	const defaultError = () => {};
	globalThis.window = {
		pagenow: 'plugins',
		wp: {
			a11y: { speak() {} },
			i18n: {
				__: (text) => text,
				sprintf: (text, value) => text.replace('%s', value),
			},
			updates: {
				isValidResponse: () => true,
				maybeHandleCredentialError: () => false,
				updatePluginError: defaultError,
			},
		},
	};
	globalThis.document = {};
	globalThis.jQuery = harness.$;

	try {
		vm.runInNewContext(source, {
			document: globalThis.document,
			jQuery: globalThis.jQuery,
			window: globalThis.window,
		});
		const args = { error: defaultError };
		harness.handlers.get('wp-plugin-updating')({}, args);
		args.error({ errorMessage: 'Failed.', slug: 'example' });
		assert.deepEqual(harness.rowSelectors, ['tr[data-slug="example"]']);
		globalThis.window.wp.updates.updatePluginError = undefined;
		const missingDefault = {};
		harness.handlers.get('wp-plugin-updating')({}, missingDefault);
		assert.equal(missingDefault.error, undefined);
	} finally {
		delete globalThis.document;
		delete globalThis.jQuery;
		delete globalThis.window;
	}
});

test('native failure callback escapes special selector values and guards missing row identifiers', () => {
	const harness = jqueryHarness();
	const speaks = [];
	const defaultError = () => {};
	globalThis.window = {
		CSS: {
			escape: (value) => String(value).replace(/([^\w-])/g, '\\$1'),
		},
		pagenow: 'plugins',
		wp: {
			a11y: { speak: (...args) => speaks.push(args) },
			i18n: {
				__: (text) => text,
				_x: (text) => text,
				sprintf: (text, value) => text.replace('%s', value),
			},
			updates: {
				isValidResponse: () => true,
				maybeHandleCredentialError: () => false,
				updatePluginError: defaultError,
			},
		},
	};
	globalThis.document = {};
	globalThis.jQuery = harness.$;

	try {
		vm.runInNewContext(source, {
			document: globalThis.document,
			jQuery: globalThis.jQuery,
			window: globalThis.window,
		});
		const args = { error: defaultError };
		harness.handlers.get('wp-plugin-updating')({}, args);

		// With window.CSS.escape available, special characters are escaped via CSS.escape.
		args.error({
			errorMessage: 'Quoted failure.',
			plugin: 'bad"plugin/file.php',
		});
		assert.deepEqual(harness.rowSelectors, [
			'tr[data-plugin="bad\\"plugin\\/file\\.php"]',
		]);

		// Without window.CSS.escape, the fallback still escapes quotes and backslashes.
		delete globalThis.window.CSS;
		args.error({
			errorMessage: 'Slug failure.',
			slug: 'bad"slug\\name',
		});
		assert.deepEqual(harness.rowSelectors, [
			'tr[data-plugin="bad\\"plugin\\/file\\.php"]',
			'tr[data-slug="bad\\"slug\\\\name"]',
		]);

		// Missing both plugin and slug avoids querying tr[data-slug="undefined"] while preserving cleanup/a11y.
		const selectorCountBefore = harness.rowSelectors.length;
		const callsBefore = harness.calls.length;
		const bareResponse = { errorMessage: 'Missing row id.' };
		args.error(bareResponse);
		assert.equal(harness.rowSelectors.length, selectorCountBefore);
		assert.deepEqual(harness.calls.slice(callsBefore), [
			['#wp-admin-bar-updates.removeClass', 'spin'],
			['trigger', 'wp-plugin-update-error', bareResponse],
		]);
		assert.deepEqual(speaks.at(-1), [
			'Update failed: Missing row id.',
			'assertive',
		]);
	} finally {
		delete globalThis.document;
		delete globalThis.jQuery;
		delete globalThis.window;
	}
});
