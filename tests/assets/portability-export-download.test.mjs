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
