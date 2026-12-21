import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster-portability.js', import.meta.url),
	'utf8'
);

function loadInitPortabilityExportDownload() {
	const start = source.indexOf('\tfunction initPortabilityExportDownload()');
	assert.notEqual(start, -1, 'initPortabilityExportDownload must exist.');
	let depth = 0;
	for (let i = source.indexOf('{', start); i < source.length; i++) {
		if (source[i] === '{') {
			depth += 1;
		} else if (source[i] === '}' && --depth === 0) {
			return Function(
				'__',
				`"use strict"; return (${source.slice(start, i + 1)});`
			)((msg) => msg);
		}
	}
	assert.fail('initPortabilityExportDownload must be complete.');
}

const zipResponse = (headers) => ({
	ok: true,
	blob: async () => new Blob(['zip']),
	headers: { get: (name) => headers[name.toLowerCase()] ?? null },
});

const jsonError = (data) => ({
	ok: false,
	headers: { get: () => 'application/json' },
	json: async () => ({ success: false, data }),
});

async function runExport(responses, locationHref = null) {
	const queue = Array.isArray(responses) ? responses : [responses];
	let onSubmit = null;
	let callIndex = 0;
	const [links, revoked, intents, toasts, announcements] = Array.from(
		{ length: 5 },
		() => []
	);
	const messageText = {
		childNodes: [],
		appendChild(node) {
			this.childNodes.push(node);
		},
		get textContent() {
			return this.childNodes.map((n) => n.textContent).join('');
		},
		set textContent(value) {
			this.childNodes = value
				? [{ type: 'text', textContent: value }]
				: [];
		},
	};
	const message = {
		hidden: true,
		querySelector: (s) =>
			s === '[data-portability-export-message-text]' ? messageText : null,
	};
	const submit = { disabled: false, setAttribute() {}, removeAttribute() {} };
	const form = {
		addEventListener: (_t, fn) => {
			onSubmit = fn;
		},
		querySelector: (s) =>
			s === '[data-portability-export-submit]' ? submit : null,
	};
	const root = {
		querySelector: (s) =>
			({
				'[data-portability-export-form]': form,
				'[data-portability-export-message]': message,
			})[s] || null,
	};

	globalThis.document = {
		body: { appendChild: (link) => links.push(link) },
		createTextNode: (text) => ({ type: 'text', textContent: text }),
		createElement: (tag) => ({
			type: 'element',
			tagName: tag.toUpperCase(),
			href: '',
			textContent: '',
			click() {
				this.clicked = true;
			},
			remove() {
				this.removed = true;
			},
		}),
		querySelector: (s) => (s === '.ran-booster-portability' ? root : null),
	};
	globalThis.FormData = class {
		append() {}
	};
	globalThis.window = {
		...(locationHref ? { location: { href: locationHref } } : {}),
		fetch: async () => queue[callIndex++],
		ranBoosterPortability: {
			ajaxUrl: 'https://example.test/wp-admin/admin-ajax.php',
		},
		ranBoosterNotice: { setIntent: (_host, i) => intents.push(i) },
		ranBoosterAnnounce: (text, politeness) =>
			announcements.push({ text, politeness }),
		ranBoosterFeedback: {
			show: (text, opts) => {
				toasts.push({ text, intent: opts?.intent });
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
		const snapshots = [];
		for (let i = 0; i < queue.length; i++) {
			await onSubmit({
				defaultPrevented: false,
				preventDefault() {
					this.defaultPrevented = true;
				},
			});
			snapshots.push({
				messageHidden: message.hidden,
				messageText: messageText.textContent,
				childNodes: messageText.childNodes.map(
					({ type, tagName, href, textContent }) =>
						tagName
							? { type, tagName, href, textContent }
							: { type, textContent }
				),
				lastIntent: intents.at(-1),
			});
		}
		return {
			download: links[0]?.download,
			clicked: links[0]?.clicked,
			removed: links[0]?.removed,
			revoked,
			toasts,
			announcements,
			snapshots,
			...snapshots.at(-1),
		};
	} finally {
		delete globalThis.FormData;
		delete globalThis.document;
		delete globalThis.window;
	}
}

test('Blueprint export download allowlists valid server filenames and rejects traversal or forged Content-Disposition headers', async () => {
	const validFilenames = [
		`20261028-100000_${'a'.repeat(200)}${'b'.repeat(13)}_ran_booster_blueprint.zip`,
		'20261028-100000_utf8-42c39c434845522e6465_ran_booster_blueprint.zip',
		'20261028-100000_ipv6---ffff-192021_ran_booster_blueprint.zip',
	];
	for (const filename of validFilenames) {
		const r = await runExport(
			zipResponse({
				'content-type': 'application/zip',
				'content-disposition': `attachment; filename="${filename}"`,
			})
		);
		assert.equal(r.download, filename);
		assert.equal(r.clicked, true);
		assert.equal(r.removed, true);
		assert.deepEqual(r.revoked, ['blob:blueprint']);
	}

	const invalidDispositions = [
		'',
		'attachment; filename="../../secret.zip"',
		'attachment; filename="20261028-100000_example.com_ran_booster_blueprint.zip"',
		'attachment; filename="20261028-100000_utf8_42f_ran_booster_blueprint.zip"',
		'attachment; filename="20261028-100000_examplecom_ran_booster_blueprint.zip"; filename="other.zip"',
		`attachment; filename="20261028-100000_${'a'.repeat(214)}_ran_booster_blueprint.zip"`,
		'attachment; filename="20261028-100000_examplecom_ran_booster_blueprint.zip"\r\nX-Forged: true',
	];
	for (const disposition of invalidDispositions) {
		const r = await runExport(
			zipResponse({
				'content-type': 'application/zip',
				'content-disposition': disposition,
			})
		);
		assert.equal(
			r.download,
			'ran-booster-blueprint.zip',
			`Expected fallback for ${JSON.stringify(disposition)}`
		);
	}
});

test('Blueprint requirement warning header reports warning only for bounded positive integers 1..128', async () => {
	for (const count of ['1', '128']) {
		const r = await runExport(
			zipResponse({
				'content-type': 'application/zip',
				'x-ran-blueprint-requirement-warnings': count,
			})
		);
		assert.equal(r.messageHidden, false);
		assert.equal(r.lastIntent, 'warning');
		assert.equal(r.toasts.length, 0);
		assert.match(r.messageText, /omitted/);
	}

	for (const count of [null, '0', '-1', '129', '1.5', '01', '1x', '1e2']) {
		const headers = { 'content-type': 'application/zip' };
		if (count !== null) {
			headers['x-ran-blueprint-requirement-warnings'] = count;
		}
		const r = await runExport(zipResponse(headers));
		assert.equal(r.messageHidden, true);
		assert.equal(r.toasts.length, 1);
		assert.equal(r.toasts[0].intent, 'success');
	}
});

const STORAGE_ERROR =
	'Encrypted credential storage is unavailable, so Booster did not export credentials.';
const STORAGE_LABEL = 'Encrypted credential storage';
const STORAGE_URL =
	'https://example.test/wp-admin/admin.php?page=ran-booster-settings#ran-booster-storage';
const TRANSPORTER_URL =
	'https://example.test/wp-admin/admin.php?page=ran-booster&tab=transporter';
const storageError = (link) =>
	jsonError(
		link ? { message: STORAGE_ERROR, link } : { message: STORAGE_ERROR }
	);

test('Blueprint export error renders structured same-origin and relative admin links safely via DOM APIs while announcing plain text', async () => {
	const { snapshots, announcements } = await runExport(
		[
			storageError({ url: STORAGE_URL, label: STORAGE_LABEL }),
			zipResponse({ 'content-type': 'application/zip' }),
		],
		TRANSPORTER_URL
	);

	assert.equal(snapshots[0].messageHidden, false);
	assert.equal(snapshots[0].lastIntent, 'error');
	assert.equal(snapshots[0].messageText, STORAGE_ERROR);
	assert.deepEqual(snapshots[0].childNodes, [
		{
			type: 'element',
			tagName: 'A',
			href: STORAGE_URL,
			textContent: STORAGE_LABEL,
		},
		{
			type: 'text',
			textContent:
				' is unavailable, so Booster did not export credentials.',
		},
	]);
	assert.deepEqual(announcements, [
		{ text: '', politeness: 'assertive' },
		{ text: STORAGE_ERROR, politeness: 'assertive' },
		{ text: '', politeness: 'assertive' },
		{ text: '', politeness: 'assertive' },
	]);
	assert.equal(snapshots[1].messageHidden, true);
	assert.deepEqual(snapshots[1].childNodes, []);

	const relative = await runExport(
		storageError({
			url: 'admin.php?page=ran-booster-settings#ran-booster-storage',
			label: STORAGE_LABEL,
		}),
		TRANSPORTER_URL
	);
	assert.equal(relative.childNodes[0].tagName, 'A');
	assert.equal(relative.childNodes[0].href, STORAGE_URL);
});

test('Blueprint export error falls back to plain text when link metadata is missing, mismatched, unsafe, or cross-origin', async () => {
	const rejected = [
		null,
		['javascript:alert(1)'],
		['data:text/html,<script>alert(1)</script>'],
		['//evil.test/wp-admin/admin.php'],
		['/\\evil.test/wp-admin/admin.php'],
		['https://example.test/wp-admin/admin.php\u0007'],
		['https://evil.test/wp-admin/admin.php'],
		[STORAGE_URL, 'Phrase not in message'],
	];

	for (const entry of rejected) {
		const link = entry
			? { url: entry[0], label: entry[1] ?? STORAGE_LABEL }
			: null;
		const r = await runExport(storageError(link));
		assert.equal(r.messageHidden, false);
		assert.equal(r.messageText, STORAGE_ERROR);
		assert.equal(
			r.childNodes.some((n) => n.tagName === 'A'),
			false,
			`Expected no anchor for ${JSON.stringify(link)}`
		);
	}
});
