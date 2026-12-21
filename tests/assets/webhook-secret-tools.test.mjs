import assert from 'node:assert/strict';
import { Buffer } from 'node:buffer';
import fs from 'node:fs';
import test from 'node:test';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster-secure-inputs.js', import.meta.url),
	'utf8'
);

function loadFunction(name, dependencies = {}) {
	const signature =
		name === 'copyToClipboard'
			? `\tasync function ${name}(`
			: `\tfunction ${name}(`;
	const start = source.indexOf(signature);
	assert.notEqual(start, -1, `The ${name} function must exist.`);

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
	assert.notEqual(end, -1, `The ${name} function must be complete.`);

	return Function(
		...Object.keys(dependencies),
		`"use strict"; return (${source.slice(start, end)});`
	)(...Object.values(dependencies));
}

function tinyClassList() {
	const set = new Set();
	return {
		add: (...names) => names.forEach((n) => set.add(n)),
		remove: (...names) => names.forEach((n) => set.delete(n)),
		toggle(name, force) {
			if (force) {
				set.add(name);
			} else {
				set.delete(name);
			}
		},
		contains: (name) => set.has(name),
	};
}

function tinyControl(attrs = {}) {
	const map = new Map(Object.entries(attrs));
	const listeners = new Map();
	return {
		isConnected: true,
		disabled: false,
		hidden: false,
		dataset: {},
		classList: tinyClassList(),
		listeners,
		addEventListener: (type, fn) => listeners.set(type, fn),
		getAttribute: (name) => map.get(name) ?? null,
		setAttribute: (name, value) => map.set(name, String(value)),
		removeAttribute: (name) => map.delete(name),
	};
}

test('generateSecureBase64Url emits a 64-character base64url secret and fails closed without CSPRNG', () => {
	const generate = loadFunction('generateSecureBase64Url', {
		window: {
			btoa: (value) => Buffer.from(value, 'binary').toString('base64'),
			crypto: {
				getRandomValues(bytes) {
					assert.ok(bytes instanceof Uint8Array);
					assert.equal(bytes.length, 48);
					bytes.fill(251);
					return bytes;
				},
			},
		},
	});

	const secret = generate(48);
	assert.match(secret, /^[A-Za-z0-9_-]{64}$/);
	assert.equal(secret.startsWith('whsec_'), false);
	assert.throws(() => generate(0));
	assert.throws(() => generate(31));

	const withoutCrypto = loadFunction('generateSecureBase64Url', {
		window: {
			btoa: (value) => Buffer.from(value, 'binary').toString('base64'),
		},
	});
	assert.throws(() => withoutCrypto(48));
});

test('generateStandardWebhooksSecret emits canonical whsec_ standard base64 with + / and = padding', () => {
	const generate = loadFunction('generateStandardWebhooksSecret', {
		window: {
			btoa: (value) => Buffer.from(value, 'binary').toString('base64'),
			crypto: {
				getRandomValues(bytes) {
					assert.ok(bytes instanceof Uint8Array);
					assert.equal(bytes.length, 32);
					for (let index = 0; index < bytes.length; index++) {
						bytes[index] = index % 2 === 0 ? 0xfb : 0xff;
					}
					return bytes;
				},
			},
		},
	});

	const secret = generate(32);
	assert.match(secret, /^whsec_[A-Za-z0-9+/]{43}=$/);
	assert.equal(secret.includes('+'), true);
	assert.equal(secret.includes('/'), true);
	assert.equal(secret.includes('-'), false);
	const encoded = secret.slice('whsec_'.length);
	assert.equal(Buffer.from(encoded, 'base64').toString('base64'), encoded);
	assert.equal(Buffer.from(encoded, 'base64').length, 32);
	assert.throws(() => generate(23));

	const withoutCrypto = loadFunction('generateStandardWebhooksSecret', {
		window: {
			btoa: (value) => Buffer.from(value, 'binary').toString('base64'),
		},
	});
	assert.throws(() => withoutCrypto(32));
});

test('readCopyValue trims secrets only when requested and secure-inputs never falls back to Math.random', () => {
	const readCopyValue = loadFunction('readCopyValue');
	assert.equal(
		readCopyValue({
			value: '  exact-manual-webhook-secret  ',
			dataset: { copyValue: 'trim' },
		}),
		'exact-manual-webhook-secret'
	);
	assert.equal(
		readCopyValue({
			value: '  keep-spaces  ',
			dataset: {},
		}),
		'  keep-spaces  '
	);
	assert.doesNotMatch(source, /Math\.random/);
});

test('copyToClipboard failure keeps masked secret masked and emits secret-free status text', async () => {
	const readCopyValue = loadFunction('readCopyValue');
	const clipboardStates = new WeakMap();
	const resetClipboard = loadFunction('resetClipboard', {
		clipboardStates,
		window: { clearTimeout() {} },
	});
	const copyToClipboard = loadFunction('copyToClipboard', {
		__: (msg) => msg,
		clipboardStates,
		readCopyValue,
		resetClipboard,
		window: {
			navigator: {
				clipboard: {
					writeText: async () => {
						throw new Error('denied');
					},
				},
			},
		},
	});

	const input = {
		...tinyControl(),
		type: 'password',
		value: 'super-secret-synthetic-token-123456',
		dataset: { copyValue: 'trim' },
		focus() {
			this.focused = true;
		},
		select() {
			this.selected = true;
		},
	};
	const status = {
		...tinyControl(),
		textContent: '',
		dataset: {
			copiedMessage: 'Secret copied.',
			copyFailedMessage: 'Clipboard failed; copy manually.',
			copyMaskedFailedMessage:
				'Clipboard failed; choose Show secret, then copy manually.',
		},
	};
	const root = {
		querySelector: (sel) => (sel === '[data-copy-value]' ? input : status),
	};
	const button = {
		...tinyControl({ 'aria-label': 'Copy secret' }),
		closest: () => root,
	};

	await copyToClipboard(button);
	assert.equal(input.type, 'password');
	assert.equal(
		status.textContent,
		'Clipboard failed; choose Show secret, then copy manually.'
	);
	assert.equal(status.textContent.includes(input.value), false);
});

test('initGeneratedSecretTools preserves existing secret on generation failure and emits secret-free status', () => {
	const readCopyValue = loadFunction('readCopyValue');
	const initSecretVisibility = loadFunction('initSecretVisibility');
	const initGeneratedSecretTools = loadFunction('initGeneratedSecretTools', {
		readCopyValue,
		resetClipboard() {},
		initSecretVisibility,
		generateSecureBase64Url() {
			throw new Error('csprng unavailable');
		},
	});

	const input = {
		...tinyControl(),
		type: 'password',
		value: 'existing-secret-must-survive-failure',
		dataset: { copyValue: 'trim' },
	};
	const visibility = tinyControl({ 'aria-label': 'Show secret' });
	visibility.dataset = {
		showLabel: 'Show secret',
		hideLabel: 'Hide secret',
	};
	const visibilityIcon = tinyControl();
	const generate = tinyControl();
	const copy = tinyControl();
	const status = {
		...tinyControl(),
		textContent: '',
		dataset: {
			generatedMessage: 'Secret generated.',
			generationFailedMessage: 'Secure generation unavailable.',
		},
	};

	const tools = initGeneratedSecretTools({
		input,
		visibility,
		visibilityIcon,
		generate,
		copy,
		status,
		byteLength: 48,
	});

	assert.equal(tools.generate(), false);
	assert.equal(input.value, 'existing-secret-must-survive-failure');
	assert.equal(input.type, 'password');
	assert.equal(status.textContent, 'Secure generation unavailable.');
	assert.equal(status.textContent.includes(input.value), false);
});
