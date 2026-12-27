import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const source = fs.readFileSync(
	new URL('../../assets/native-update-error.js', import.meta.url),
	'utf8'
);

function bootUpdateError({ pagenow = 'plugins', updates = {}, i18n } = {}) {
	const handlers = new Map();
	const calls = [];
	const rowSelectors = [];
	const speaks = [];
	const defaultError = () => {};
	const record = (prefix, methods) =>
		Object.fromEntries(
			methods.map((method) => [
				method,
				function (...args) {
					calls.push([`${prefix}.${method}`, ...args]);
					return this;
				},
			])
		);
	const message = {
		...record('message', [
			'addClass',
			'attr',
			'html',
			'removeAttr',
			'removeClass',
		]),
		find() {
			return this;
		},
	};
	const row = {
		...record('row', ['addClass', 'removeClass']),
		find: () => message,
	};
	const $ = (target) => {
		if (typeof target === 'string' && target.startsWith('tr[data-')) {
			rowSelectors.push(target);
			return row;
		}
		return {
			on(event, callback) {
				for (const name of event.split(/\s+/)) {
					handlers.set(name, callback);
				}
				return this;
			},
			removeClass(value) {
				calls.push([`${target}.removeClass`, value]);
				return this;
			},
			trigger(event, value) {
				calls.push(['trigger', event, value]);
				return this;
			},
		};
	};
	const win = {
		CSS: {
			escape: (value) => String(value).replace(/([^\w-])/g, '\\$1'),
		},
		pagenow,
		wp: {
			a11y: { speak: (...args) => speaks.push(args) },
			i18n: i18n ?? {
				__: (text) => text,
				_x: (text) => text,
				sprintf: (text, value) => text.replace('%s', value),
			},
			updates: {
				isValidResponse: () => true,
				maybeHandleCredentialError: () => false,
				updatePluginError: defaultError,
				...updates,
			},
		},
	};
	vm.runInNewContext(source, { document: {}, jQuery: $, window: win });
	return {
		calls,
		defaultError,
		rowSelectors,
		speaks,
		window: win,
		updating: (args) => handlers.get('wp-plugin-updating')({}, args),
	};
}

test('native Plugin-table failure callback replaces only the WordPress default and keeps WordPress cleanup', () => {
	const env = bootUpdateError({
		i18n: {
			__(text, domain) {
				assert.equal(domain, 'ran-booster');
				return text;
			},
			_x(text, context, domain) {
				assert.equal(context, 'plugin');
				assert.equal(domain, 'ran-booster');
				return text;
			},
			sprintf: (text, value) => text.replace('%s', value),
		},
	});
	const args = { error: env.defaultError };
	env.updating(args);
	assert.notEqual(args.error, env.defaultError);

	const response = {
		errorMessage: 'The update failed.',
		plugin: 'example/example.php',
		pluginName: 'Example',
	};
	args.error(response);
	assert.deepEqual(env.speaks, [
		['Update failed: The update failed.', 'assertive'],
	]);
	assert.deepEqual(env.calls, [
		['row.removeClass', 'is-enqueued'],
		['message.removeClass', 'updating-message notice-warning'],
		['message.addClass', 'notice-error'],
		['message.html', 'Update failed: The update failed.'],
		['message.attr', 'aria-label', 'Example update failed.'],
		['#wp-admin-bar-updates.removeClass', 'spin'],
		['trigger', 'wp-plugin-update-error', response],
	]);
});

test('native failure callback preserves custom callbacks and routes only Plugin tables', () => {
	const env = bootUpdateError({ pagenow: 'plugin-install' });
	const customError = () => {};
	const customArgs = { error: customError };
	env.updating(customArgs);
	assert.equal(customArgs.error, customError);

	const nonPluginDefaultArgs = { error: env.defaultError };
	env.updating(nonPluginDefaultArgs);
	assert.equal(nonPluginDefaultArgs.error, env.defaultError);

	env.window.pagenow = 'plugins-network';
	const networkCustomArgs = { error: customError };
	env.updating(networkCustomArgs);
	assert.equal(networkCustomArgs.error, customError);

	const networkArgs = { error: env.defaultError };
	env.updating(networkArgs);
	assert.notEqual(networkArgs.error, env.defaultError);
});

test('native failure callback leaves malformed and credential responses to WordPress', () => {
	let validates = 0;
	let credentials = 0;
	const env = bootUpdateError({
		updates: {
			isValidResponse: () => ++validates !== 1,
			maybeHandleCredentialError: () => {
				credentials += 1;
				return true;
			},
		},
	});
	const args = { error: env.defaultError };
	env.updating(args);
	args.error({ errorMessage: 'Credentials required.' });
	args.error('malformed response');
	assert.equal(credentials, 1);
	assert.equal(validates, 2);
	assert.deepEqual(env.calls, []);
	assert.deepEqual(env.speaks, []);
});

test('native failure callback uses slug fallback, removes aria-label without pluginName, and ignores absent default', () => {
	const env = bootUpdateError();
	const args = { error: env.defaultError };
	env.updating(args);
	args.error({ errorMessage: 'Failed.', slug: 'example' });
	assert.deepEqual(env.rowSelectors, ['tr[data-slug="example"]']);
	assert.ok(
		env.calls.some(
			([name, attr]) =>
				name === 'message.removeAttr' && attr === 'aria-label'
		)
	);

	env.window.wp.updates.updatePluginError = undefined;
	const missingDefault = {};
	env.updating(missingDefault);
	assert.equal(missingDefault.error, undefined);
});

test('native failure callback escapes special selector values and guards missing row identifiers', () => {
	const env = bootUpdateError();
	const args = { error: env.defaultError };
	env.updating(args);

	args.error({
		errorMessage: 'Quoted failure.',
		plugin: 'bad"plugin/file.php',
	});
	args.error({
		errorMessage: 'Slug failure.',
		slug: 'bad"slug\\name',
	});
	assert.deepEqual(env.rowSelectors, [
		'tr[data-plugin="bad\\"plugin\\/file\\.php"]',
		'tr[data-slug="bad\\"slug\\\\name"]',
	]);

	// Missing both plugin and slug avoids querying tr[data-slug="undefined"] while preserving cleanup and a11y.
	const selectorCountBefore = env.rowSelectors.length;
	const callsBefore = env.calls.length;
	const bareResponse = { errorMessage: 'Missing row id.' };
	args.error(bareResponse);
	assert.equal(env.rowSelectors.length, selectorCountBefore);
	assert.deepEqual(env.calls.slice(callsBefore), [
		['#wp-admin-bar-updates.removeClass', 'spin'],
		['trigger', 'wp-plugin-update-error', bareResponse],
	]);
	assert.deepEqual(env.speaks.at(-1), [
		'Update failed: Missing row id.',
		'assertive',
	]);
});
