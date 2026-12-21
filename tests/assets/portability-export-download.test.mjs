import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster-portability.js', import.meta.url),
	'utf8'
);

function loadInitPortabilityExportDownload() {
	const signature = '\tfunction initPortabilityExportDownload()';
	const start = source.indexOf(signature);
	assert.notEqual(start, -1, 'initPortabilityExportDownload must exist.');
	let depth = 0;
	let end = -1;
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
				end = index + 1;
				break;
			}
		}
	}
	assert.notEqual(end, -1, 'initPortabilityExportDownload must be complete.');
	return Function(
		'__',
		`"use strict"; return (${source.slice(start, end)});`
	)((message) => message);
}

async function runExportWithHeaders(headerMap) {
	const listeners = new Map();
	const links = [];
	const revoked = [];
	const intents = [];
	const toasts = [];
	const messageText = { textContent: '' };
	const message = {
		hidden: true,
		querySelector: (sel) =>
			sel === '[data-portability-export-message-text]'
				? messageText
				: null,
	};
	const submit = {
		disabled: false,
		setAttribute() {},
		removeAttribute() {},
	};
	const form = {
		addEventListener: (type, fn) => listeners.set(type, fn),
		querySelector: (sel) =>
			sel === '[data-portability-export-submit]' ? submit : null,
	};
	const root = {
		querySelector: (sel) =>
			({
				'[data-portability-export-form]': form,
				'[data-portability-export-message]': message,
			})[sel] || null,
	};

	globalThis.document = {
		body: { appendChild: (link) => links.push(link) },
		createElement: () => ({
			click() {
				this.clicked = true;
			},
			remove() {
				this.removed = true;
			},
		}),
		querySelector: (sel) =>
			sel === '.ran-booster-portability' ? root : null,
	};
	globalThis.FormData = class {
		append() {}
	};
	globalThis.window = {
		fetch: async () => ({
			ok: true,
			blob: async () => new Blob(['zip']),
			headers: {
				get: (name) => headerMap[name.toLowerCase()] ?? null,
			},
		}),
		ranBoosterPortability: {
			ajaxUrl: 'https://example.test/wp-admin/admin-ajax.php',
		},
		ranBoosterNotice: {
			setIntent(_host, intent) {
				intents.push(intent);
			},
		},
		ranBoosterAnnounce() {},
		ranBoosterFeedback: {
			show(text, options) {
				toasts.push({ text, intent: options?.intent });
				return true;
			},
		},
		URL: {
			createObjectURL: () => 'blob:blueprint',
			revokeObjectURL: (url) => revoked.push(url),
		},
	};

	try {
		loadInitPortabilityExportDownload()();
		await listeners.get('submit')({
			defaultPrevented: false,
			preventDefault() {
				this.defaultPrevented = true;
			},
		});
		return {
			download: links[0]?.download,
			clicked: links[0]?.clicked,
			removed: links[0]?.removed,
			revoked,
			messageHidden: message.hidden,
			messageText: messageText.textContent,
			lastIntent: intents.at(-1),
			toasts,
		};
	} finally {
		delete globalThis.FormData;
		delete globalThis.document;
		delete globalThis.window;
	}
}

test('Blueprint export download allowlists valid server filenames and rejects traversal or forged Content-Disposition headers', async () => {
	const validFilenames = [
		'20261028-100000_' +
			'a'.repeat(200) +
			'b'.repeat(13) +
			'_ran_booster_blueprint.zip',
		'20261028-100000_utf8-42c39c434845522e6465_ran_booster_blueprint.zip',
		'20261028-100000_ipv6---ffff-192021_ran_booster_blueprint.zip',
	];

	for (const filename of validFilenames) {
		const result = await runExportWithHeaders({
			'content-type': 'application/zip',
			'content-disposition': `attachment; filename="${filename}"`,
		});
		assert.equal(result.download, filename);
		assert.equal(result.clicked, true);
		assert.equal(result.removed, true);
		assert.deepEqual(result.revoked, ['blob:blueprint']);
	}

	const invalidDispositions = [
		'',
		'attachment; filename="../../secret.zip"',
		'attachment; filename="20261028-100000_example.com_ran_booster_blueprint.zip"',
		'attachment; filename="20261028-100000_utf8_42f_ran_booster_blueprint.zip"',
		'attachment; filename="20261028-100000_examplecom_ran_booster_blueprint.zip"; filename="other.zip"',
		'attachment; filename="20261028-100000_' +
			'a'.repeat(214) +
			'_ran_booster_blueprint.zip"',
		'attachment; filename="20261028-100000_examplecom_ran_booster_blueprint.zip"\r\nX-Forged: true',
	];

	for (const disposition of invalidDispositions) {
		const result = await runExportWithHeaders({
			'content-type': 'application/zip',
			'content-disposition': disposition,
		});
		assert.equal(
			result.download,
			'ran-booster-blueprint.zip',
			`Expected fallback for ${JSON.stringify(disposition)}`
		);
	}
});

test('Blueprint requirement warning header reports warning only for bounded positive integers 1..128', async () => {
	for (const count of ['1', '128']) {
		const result = await runExportWithHeaders({
			'content-type': 'application/zip',
			'x-ran-blueprint-requirement-warnings': count,
		});
		assert.equal(result.messageHidden, false);
		assert.equal(result.lastIntent, 'warning');
		assert.equal(result.toasts.length, 0);
		assert.match(result.messageText, /omitted/);
	}

	for (const count of [null, '0', '-1', '129', '1.5', '01', '1x', '1e2']) {
		const headers = { 'content-type': 'application/zip' };
		if (count !== null) {
			headers['x-ran-blueprint-requirement-warnings'] = count;
		}
		const result = await runExportWithHeaders(headers);
		assert.equal(result.messageHidden, true);
		assert.equal(result.toasts.length, 1);
		assert.equal(result.toasts[0].intent, 'success');
	}
});

async function runExportErrorSequence(responses, locationHref = null) {
	const listeners = new Map();
	const intents = [];
	const announcements = [];
	const messageText = {
		childNodes: [],
		appendChild(node) {
			this.childNodes.push(node);
		},
		get textContent() {
			return this.childNodes.map((node) => node.textContent).join('');
		},
		set textContent(value) {
			this.childNodes = value
				? [{ type: 'text', textContent: value }]
				: [];
		},
	};
	const message = {
		hidden: true,
		querySelector: (sel) =>
			sel === '[data-portability-export-message-text]'
				? messageText
				: null,
	};
	const submit = {
		disabled: false,
		setAttribute() {},
		removeAttribute() {},
	};
	const form = {
		addEventListener: (type, fn) => listeners.set(type, fn),
		querySelector: (sel) =>
			sel === '[data-portability-export-submit]' ? submit : null,
	};
	const root = {
		querySelector: (sel) =>
			({
				'[data-portability-export-form]': form,
				'[data-portability-export-message]': message,
			})[sel] || null,
	};

	let callIndex = 0;
	globalThis.document = {
		body: { appendChild() {} },
		createTextNode: (text) => ({ type: 'text', textContent: text }),
		createElement: (tag) => ({
			type: 'element',
			tagName: tag.toUpperCase(),
			href: '',
			textContent: '',
			click() {},
			remove() {},
		}),
		querySelector: (sel) =>
			sel === '.ran-booster-portability' ? root : null,
	};
	globalThis.FormData = class {
		append() {}
	};
	globalThis.window = {
		...(locationHref ? { location: { href: locationHref } } : {}),
		fetch: async () => {
			const current = responses[callIndex++];
			return current;
		},
		ranBoosterPortability: {
			ajaxUrl: 'https://example.test/wp-admin/admin-ajax.php',
		},
		ranBoosterNotice: {
			setIntent(_host, intent) {
				intents.push(intent);
			},
		},
		ranBoosterAnnounce(text, politeness) {
			announcements.push({ text, politeness });
		},
		ranBoosterFeedback: {
			show() {
				return true;
			},
		},
		URL: {
			createObjectURL: () => 'blob:blueprint',
			revokeObjectURL() {},
		},
	};

	try {
		loadInitPortabilityExportDownload()();
		const snapshots = [];
		for (let i = 0; i < responses.length; i++) {
			await listeners.get('submit')({
				defaultPrevented: false,
				preventDefault() {
					this.defaultPrevented = true;
				},
			});
			snapshots.push({
				messageHidden: message.hidden,
				text: messageText.textContent,
				childNodes: messageText.childNodes.map((node) =>
					node.type === 'element'
						? {
								type: node.type,
								tagName: node.tagName,
								href: node.href,
								textContent: node.textContent,
							}
						: {
								type: node.type,
								textContent: node.textContent,
							}
				),
				lastIntent: intents.at(-1),
			});
		}
		return { snapshots, announcements };
	} finally {
		delete globalThis.FormData;
		delete globalThis.document;
		delete globalThis.window;
	}
}

test('Blueprint export error renders structured same-origin and relative admin links safely via DOM APIs while announcing plain text', async () => {
	const errorMessage =
		'Encrypted credential storage is unavailable, so Booster did not export credentials.';
	const storageUrl =
		'https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage';

	const { snapshots, announcements } = await runExportErrorSequence(
		[
			{
				ok: false,
				headers: { get: () => 'application/json' },
				json: async () => ({
					success: false,
					data: {
						message: errorMessage,
						link: {
							url: storageUrl,
							label: 'Encrypted credential storage',
						},
					},
				}),
			},
			{
				ok: true,
				blob: async () => new Blob(['zip']),
				headers: {
					get: (name) =>
						name.toLowerCase() === 'content-type'
							? 'application/zip'
							: null,
				},
			},
		],
		'https://example.test/wp-admin/admin.php?page=ran-booster&tab=transporter'
	);

	assert.equal(snapshots[0].messageHidden, false);
	assert.equal(snapshots[0].lastIntent, 'error');
	assert.equal(snapshots[0].text, errorMessage);
	assert.deepEqual(snapshots[0].childNodes, [
		{
			type: 'element',
			tagName: 'A',
			href: storageUrl,
			textContent: 'Encrypted credential storage',
		},
		{
			type: 'text',
			textContent:
				' is unavailable, so Booster did not export credentials.',
		},
	]);
	assert.deepEqual(announcements, [
		{ text: '', politeness: 'assertive' },
		{ text: errorMessage, politeness: 'assertive' },
		{ text: '', politeness: 'assertive' },
		{ text: '', politeness: 'assertive' },
	]);
	assert.equal(snapshots[1].messageHidden, true);
	assert.deepEqual(snapshots[1].childNodes, []);

	// Relative admin path resolves against the current origin.
	const relative = await runExportErrorSequence(
		[
			{
				ok: false,
				headers: { get: () => 'application/json' },
				json: async () => ({
					success: false,
					data: {
						message: errorMessage,
						link: {
							url: 'admin.php?page=ran-booster-settings#ran-booster-storage',
							label: 'Encrypted credential storage',
						},
					},
				}),
			},
		],
		'https://example.test/wp-admin/admin.php?page=ran-booster&tab=transporter'
	);
	assert.equal(relative.snapshots[0].childNodes[0].tagName, 'A');
	assert.equal(relative.snapshots[0].childNodes[0].href, storageUrl);
});

test('Blueprint export error falls back to plain text when link metadata is missing or URL is unsafe or cross-origin', async () => {
	const errorMessage =
		'Encrypted credential storage is unavailable, so Booster did not export credentials.';
	const rejectedLinks = [
		null,
		{ url: 'javascript:alert(1)', label: 'Encrypted credential storage' },
		{
			url: 'data:text/html,<script>alert(1)</script>',
			label: 'Encrypted credential storage',
		},
		{
			url: '//evil.test/wp-admin/admin.php',
			label: 'Encrypted credential storage',
		},
		{
			url: '/\\evil.test/wp-admin/admin.php',
			label: 'Encrypted credential storage',
		},
		{
			url: 'https://evil.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage',
			label: 'Encrypted credential storage',
		},
		{
			url: 'https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage',
			label: 'Phrase not in message',
		},
	];

	for (const link of rejectedLinks) {
		const { snapshots } = await runExportErrorSequence([
			{
				ok: false,
				headers: { get: () => 'application/json' },
				json: async () => ({
					success: false,
					data: link
						? { message: errorMessage, link }
						: { message: errorMessage },
				}),
			},
		]);
		assert.equal(snapshots[0].messageHidden, false);
		assert.equal(snapshots[0].text, errorMessage);
		assert.equal(
			snapshots[0].childNodes.some((node) => node.tagName === 'A'),
			false,
			`Expected no anchor for ${JSON.stringify(link)}`
		);
	}
});
