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
		foundation.length + adapter.length <= 139980,
		'foundation and adapter raw'
	);
	assert.ok(
		gzipSync(foundation).length + gzipSync(adapter).length <= 29900,
		'foundation and adapter gzip sum'
	);
	assert.ok(overlay.length <= 375000, 'overlay raw');
	assert.ok(gzipSync(overlay).length <= 96000, 'overlay gzip');
	assert.ok(
		overlay.toString('utf8').includes(`./${entries.foundation}`),
		'overlay imports canonical foundation'
	);
});

test('host React loads the foundation once and overlay extends the same object', async () => {
	const React = require('react');
	globalThis.window = {};
	globalThis.React = React;
	globalThis.ReactDOM = require('react-dom');
	globalThis.ReactJSXRuntime = require('react/jsx-runtime');
	const translated = [];
	globalThis.wp = {
		i18n: {
			__: (message) => {
				translated.push(message);
				return message === 'Close' ? 'Fermer' : message;
			},
			isRTL: () => false,
		},
		a11y: { speak: () => {} },
	};
	try {
		await import(
			pathToFileURL(fileURLToPath(new URL(entries.foundation, assets)))
				.href
		);
		const ui = globalThis.window.ranBoosterUI;
		assert.deepEqual(Object.keys(ui).sort(), [
			'Button',
			'CollapsibleCard',
			'NoticeDescription',
			'NoticeRoot',
			'Switch',
			'createRepositoryNavigationBridge',
			'createSectionNavigation',
			'version',
		]);
		assert.equal(ui.version, '0.26.0');
		assert.ok(ui.Switch);
		assert.deepEqual(Object.keys(ui.CollapsibleCard).sort(), [
			'Content',
			'Header',
			'Root',
		]);
		await import(
			pathToFileURL(fileURLToPath(new URL(entries.overlay, assets))).href
		);
		assert.equal(globalThis.window.ranBoosterUI, ui);
		assert.equal(ui.CardRoot, undefined);
		assert.deepEqual(Object.keys(ui.AlertDialog).sort(), [
			'Popup',
			'Portal',
			'Root',
		]);
		assert.deepEqual(Object.keys(ui.Dialog).sort(), [
			'CloseIconButton',
			'Content',
			'Description',
			'Footer',
			'Header',
			'Popup',
			'Portal',
			'Root',
			'Title',
		]);
		assert.deepEqual(Object.keys(ui.Tabs).sort(), [
			'List',
			'Panel',
			'Root',
			'Tab',
		]);
		assert.ok(ui.Input);
		assert.deepEqual(Object.keys(ui.Popover).sort(), [
			'Close',
			'Popup',
			'Root',
			'Title',
			'Trigger',
		]);
		const render = require('react-dom/server').renderToStaticMarkup;
		const switchMarkup = render(
			React.createElement(ui.Switch, { checked: true })
		);
		assert.match(switchMarkup, /role="switch"/);
		assert.match(switchMarkup, /aria-checked="true"/);
		const button = render(
			React.createElement(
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
		);
		assert.match(button, /<button[^>]*type="submit"/);
		assert.match(button, /name="mode"/);
		assert.match(button, /value="compact"/);
		assert.match(button, /disabled=""/);
		const content = React.createElement(
			ui.NoticeDescription,
			{ render: React.createElement('div') },
			React.createElement('p', null, 'Error details')
		);
		const html = render(
			React.createElement(ui.NoticeRoot, { intent: 'error' }, content)
		);
		assert.match(html, /<div[^>]*><p>Error details<\/p><\/div>/);
		assert.doesNotMatch(html, /role="alert"/);
		// Server markup only: Base UI links tabs to panels after mount,
		// which the browser checks cover.
		const tabsMarkup = (ids) => {
			const log = globalThis.console;
			const quiet = log.error;
			log.error = () => {};
			try {
				return render(
					React.createElement(
						ui.Tabs.Root,
						{ defaultValue: ids[0] },
						React.createElement(
							ui.Tabs.List,
							{ activateOnFocus: true },
							ids.map((id) =>
								React.createElement(
									ui.Tabs.Tab,
									{ key: id, value: id },
									id
								)
							)
						),
						ids.map((id) =>
							React.createElement(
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
		// The public Popover trigger is a native button that announces a
		// collapsed dialog popup; the popup itself portals only after mount.
		const popoverMarkup = render(
			React.createElement(
				ui.Popover.Root,
				null,
				React.createElement(
					ui.Popover.Trigger,
					{
						type: 'button',
						className: 'ran-booster-popover__trigger',
					},
					React.createElement(
						'span',
						{ className: 'screen-reader-text' },
						'About captured events'
					)
				),
				React.createElement(
					ui.Popover.Popup,
					null,
					React.createElement(ui.Popover.Title, null, 'About')
				)
			)
		);
		assert.match(popoverMarkup, /^<button[^>]*type="button"/);
		assert.match(popoverMarkup, /aria-haspopup="dialog"/);
		assert.match(popoverMarkup, /aria-expanded="false"/);
		assert.match(popoverMarkup, /class="ran-booster-popover__trigger"/);
		assert.match(
			popoverMarkup,
			/<span class="screen-reader-text">About captured events<\/span><\/button>$/
		);
		const close = render(
			React.createElement(
				ui.Dialog.Root,
				null,
				React.createElement(ui.Dialog.CloseIconButton)
			)
		);
		assert.ok(translated.includes('Close'));
		assert.match(close, /aria-label="Fermer"/);
	} finally {
		delete globalThis.window;
		delete globalThis.React;
		delete globalThis.ReactDOM;
		delete globalThis.ReactJSXRuntime;
		delete globalThis.wp;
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
				new URL(entries.overlay, assets).href,
			],
			{ cwd: fileURLToPath(root), encoding: 'utf8' }
		);
		assert.equal(run.status, 0, `${missing}: ${run.stderr}`);
	}
});

test('asset build CLIs reject unknown flags instead of writing', () => {
	for (const args of [
		['scripts/build-ui.mjs', '--chek'],
		['scripts/build-wpds-tokens.mjs', '--chek'],
		['tools/wp-ui-static/cli.mjs', '--chek'],
		['tools/wp-ui-static/cli.mjs', 'unexpected-positional'],
	]) {
		const run = spawnSync(process.execPath, args, {
			cwd: fileURLToPath(root),
			encoding: 'utf8',
		});
		assert.notEqual(
			run.status,
			0,
			`${args.join(' ')} must reject unknown arguments`
		);
	}
});
