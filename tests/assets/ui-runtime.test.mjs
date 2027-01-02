import assert from 'node:assert/strict';
import fs from 'node:fs';
import { spawnSync } from 'node:child_process';
import path from 'node:path';
import { createRequire } from 'node:module';
import test from 'node:test';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { gzipSync } from 'node:zlib';

const require = createRequire(import.meta.url);
const root = new URL('../../', import.meta.url);
const manifest = JSON.parse(
	fs.readFileSync(new URL('package.json', root), 'utf8')
);
const assets = new URL('assets/lib/', root);
const entries = JSON.parse(
	fs.readFileSync(new URL('ran-booster-ui-manifest.json', assets), 'utf8')
);
const foundation = fs.readFileSync(new URL(entries.foundation, assets));
const overlay = fs.readFileSync(new URL(entries.overlay, assets));
const adapter = fs.readFileSync(new URL('assets/ran-booster-cards.js', root));
const matchAll = (markup, patterns) =>
	patterns.forEach((pattern) => assert.match(markup, pattern));

function packageVersion(name) {
	let dir = path.dirname(require.resolve(name));
	while (!fs.existsSync(path.join(dir, 'package.json'))) {
		dir = path.dirname(dir);
	}
	return JSON.parse(fs.readFileSync(path.join(dir, 'package.json'), 'utf8'))
		.version;
}

test('UI build dependencies are pinned to installed versions', () => {
	for (const [name, expected] of [
		['@wordpress/ui', '0.26.0'],
		['esbuild', '0.25.12'],
		['rollup', '4.68.0'],
		['@rollup/plugin-node-resolve', '16.0.3'],
		['@rollup/plugin-commonjs', '29.0.3'],
	]) {
		assert.equal(manifest.devDependencies[name], expected);
		assert.equal(packageVersion(name), expected);
	}
});

test('manifest identifies two canonical assets and separate page budgets', () => {
	assert.deepEqual(Object.keys(entries).sort(), ['foundation', 'overlay']);
	assert.match(entries.foundation, /^ran-booster-ui-foundation-[\w-]+\.js$/);
	assert.match(entries.overlay, /^ran-booster-ui-overlay-[\w-]+\.js$/);
	assert.ok(
		foundation.length + adapter.length <= 116000,
		'foundation and adapter raw'
	);
	assert.ok(
		gzipSync(foundation).length + gzipSync(adapter).length <= 27700,
		'foundation and adapter gzip sum'
	);
	assert.ok(overlay.length <= 360000, 'overlay raw');
	assert.ok(gzipSync(overlay).length <= 95000, 'overlay gzip');
	assert.ok(
		overlay.toString('utf8').includes(`./${entries.foundation}`),
		'overlay imports canonical foundation'
	);
});

test('host React loads the foundation once and overlay extends the same object', async () => {
	const React = require('react');
	const h = React.createElement;
	const translated = [];
	const globals = {
		window: {},
		React,
		ReactDOM: require('react-dom'),
		ReactJSXRuntime: require('react/jsx-runtime'),
		wp: {
			i18n: {
				__: (message) => {
					translated.push(message);
					return message === 'Close' ? 'Fermer' : message;
				},
				isRTL: () => false,
			},
			a11y: { speak: () => {} },
		},
	};
	Object.assign(globalThis, globals);
	try {
		const loadAsset = (file) =>
			import(pathToFileURL(fileURLToPath(new URL(file, assets))).href);
		await loadAsset(entries.foundation);
		const ui = globalThis.window.ranBoosterUI;
		assert.equal(ui.version, '0.26.0');
		assert.deepEqual(Object.keys(ui).sort(), [
			'Button',
			'CollapsibleCard',
			'Switch',
			'createRepositoryNavigationBridge',
			'createSectionNavigation',
			'version',
		]);
		assert.ok(ui.Switch);
		assert.deepEqual(Object.keys(ui.CollapsibleCard).sort(), [
			'Content',
			'Header',
			'Root',
		]);

		await loadAsset(entries.overlay);
		assert.equal(globalThis.window.ranBoosterUI, ui);
		assert.equal(ui.CardRoot, undefined);
		assert.equal(ui.Input, undefined);
		for (const [obj, keys] of [
			[ui.AlertDialog, ['Popup', 'Portal', 'Root']],
			[
				ui.Dialog,
				[
					'CloseIconButton',
					'Content',
					'Description',
					'Footer',
					'Header',
					'Popup',
					'Portal',
					'Root',
					'Title',
				],
			],
			[ui.Tabs, ['List', 'Panel', 'Root', 'Tab']],
			[ui.Popover, ['Close', 'Popup', 'Root', 'Title', 'Trigger']],
		]) {
			assert.deepEqual(Object.keys(obj).sort(), keys);
		}

		const render = require('react-dom/server').renderToStaticMarkup;
		matchAll(render(h(ui.Switch, { checked: true })), [
			/role="switch"/,
			/aria-checked="true"/,
		]);
		matchAll(
			render(
				h(
					ui.Button,
					{
						type: 'submit',
						name: 'mode',
						value: 'compact',
						disabled: true,
						focusableWhenDisabled: false,
					},
					'Compact'
				)
			),
			[
				/<button[^>]*type="submit"/,
				/name="mode"/,
				/value="compact"/,
				/disabled=""/,
			]
		);

		// Server markup only: Base UI links tabs to panels after mount, which browser checks cover.
		const tabsMarkup = (ids) => {
			const log = globalThis.console;
			const quiet = log.error;
			log.error = () => {};
			try {
				return render(
					h(
						ui.Tabs.Root,
						{ defaultValue: ids[0] },
						h(
							ui.Tabs.List,
							{ activateOnFocus: true },
							ids.map((id) =>
								h(ui.Tabs.Tab, { key: id, value: id }, id)
							)
						),
						ids.map((id) =>
							h(
								ui.Tabs.Panel,
								{ key: id, value: id, keepMounted: true },
								`panel ${id}`
							)
						)
					)
				);
			} finally {
				log.error = quiet;
			}
		};
		const single = tabsMarkup(['details']);
		assert.equal(single.match(/role="tablist"/g).length, 1);
		assert.equal(single.match(/role="tab"/g).length, 1);
		assert.match(single, /role="tab" aria-selected="true"/);
		assert.equal(single.match(/role="tabpanel"/g).length, 1);
		assert.doesNotMatch(single, /role="tabpanel"[^>]*hidden/);

		const pair = tabsMarkup(['details', 'changelog']);
		assert.equal(pair.match(/role="tab"/g).length, 2);
		assert.equal(pair.match(/aria-selected="true"/g).length, 1);
		assert.equal(pair.match(/role="tabpanel"/g).length, 2);
		assert.match(
			pair,
			/hidden=""[^>]*role="tabpanel"[^>]*>panel changelog/
		);

		// Public Popover trigger is a native button announcing a collapsed dialog; popup portals after mount.
		matchAll(
			render(
				h(
					ui.Popover.Root,
					null,
					h(
						ui.Popover.Trigger,
						{
							type: 'button',
							className: 'ran-booster-popover__trigger',
						},
						h(
							'span',
							{ className: 'screen-reader-text' },
							'About captured events'
						)
					),
					h(
						ui.Popover.Popup,
						null,
						h(ui.Popover.Title, null, 'About')
					)
				)
			),
			[
				/^<button[^>]*type="button"/,
				/aria-haspopup="dialog"/,
				/aria-expanded="false"/,
				/class="ran-booster-popover__trigger"/,
				/<span class="screen-reader-text">About captured events<\/span><\/button>$/,
			]
		);

		const close = render(
			h(ui.Dialog.Root, null, h(ui.Dialog.CloseIconButton))
		);
		assert.ok(translated.includes('Close'));
		assert.match(close, /aria-label="Fermer"/);
	} finally {
		Object.keys(globals).forEach((key) => delete globalThis[key]);
	}
});

test('foundation fails before publishing controls when either WordPress host service is missing', () => {
	const script = `
		import React from 'react';
		import * as ReactDOM from 'react-dom';
		import * as JSX from 'react/jsx-runtime';
		globalThis.window = {}; globalThis.React = React; globalThis.ReactDOM = ReactDOM; globalThis.ReactJSXRuntime = JSX;
		globalThis.wp = { i18n: {__: x => x}, a11y: {speak() {}} };
		if (process.argv[2] === 'i18n') delete globalThis.wp.i18n.__;
		if (process.argv[2] === 'a11y') delete globalThis.wp.a11y.speak;
		try { await import(process.argv[1]); process.exitCode = 2; }
		catch (error) {
			if (!error.message.includes('Missing WordPress host service') || window.ranBoosterUI !== undefined) process.exitCode = 3;
		}
	`;
	for (const missing of ['i18n', 'a11y']) {
		const run = spawnSync(
			process.execPath,
			[
				'--input-type=module',
				'-e',
				script,
				new URL(entries.foundation, assets).href,
				missing,
			],
			{ cwd: fileURLToPath(root), encoding: 'utf8' }
		);
		assert.equal(run.status, 0, `${missing}: ${run.stderr}`);
	}
});

test('asset build CLIs reject unknown flags instead of writing', () => {
	const wpUiStaticBin = fileURLToPath(
		new URL(
			process.platform === 'win32'
				? 'node_modules/.bin/wp-ui-static.cmd'
				: 'node_modules/.bin/wp-ui-static',
			root
		)
	);
	for (const [command, args] of [
		[process.execPath, ['scripts/build-ui.mjs', '--chek']],
		[process.execPath, ['scripts/build-wpds-tokens.mjs', '--chek']],
		[wpUiStaticBin, ['--chek']],
		[wpUiStaticBin, ['unexpected-positional']],
	]) {
		const run = spawnSync(command, args, {
			cwd: fileURLToPath(root),
			encoding: 'utf8',
			shell: command.endsWith('.cmd'),
		});
		assert.equal(
			run.error,
			undefined,
			`${command} ${args.join(' ')} failed to execute`
		);
		assert.notEqual(
			run.status,
			0,
			`${command} ${args.join(' ')} must reject unknown arguments`
		);
	}
});
