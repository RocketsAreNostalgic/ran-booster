import assert from 'node:assert/strict';
import { Buffer } from 'node:buffer';
import test from 'node:test';
import { loadFunction, makeEl, readAsset } from './helpers.mjs';

const source = readAsset('ran-booster-secure-inputs.js');
const btoa = (value) => Buffer.from(value, 'binary').toString('base64');
const readCopyValue = loadFunction(source, 'readCopyValue');
const loadGenerator = (name, getRandomValues) =>
	loadFunction(source, name, {
		window: {
			btoa,
			...(getRandomValues ? { crypto: { getRandomValues } } : {}),
		},
	});

test('generateSecureBase64Url emits a 64-character base64url secret and fails closed without CSPRNG', () => {
	const seen = [];
	const generate = loadGenerator('generateSecureBase64Url', (bytes) => {
		seen.push(bytes instanceof Uint8Array ? bytes.length : null);
		return bytes.fill(251);
	});

	const secret = generate(48);
	assert.match(secret, /^[A-Za-z0-9_-]{64}$/);
	assert.equal(secret.startsWith('whsec_'), false);
	assert.throws(() => generate(0));
	assert.throws(() => generate(31));
	assert.deepEqual(seen, [48]);
	assert.throws(() => loadGenerator('generateSecureBase64Url')(48));
});

test('generateStandardWebhooksSecret emits canonical whsec_ standard base64 with + / and = padding', () => {
	const seen = [];
	const generate = loadGenerator(
		'generateStandardWebhooksSecret',
		(bytes) => {
			seen.push(bytes instanceof Uint8Array ? bytes.length : null);
			for (let i = 0; i < bytes.length; i++) {
				bytes[i] = i % 2 === 0 ? 0xfb : 0xff;
			}
			return bytes;
		}
	);

	const secret = generate(32);
	assert.match(secret, /^whsec_[A-Za-z0-9+/]{43}=$/);
	assert.equal(secret.includes('+'), true);
	assert.equal(secret.includes('/'), true);
	assert.equal(secret.includes('-'), false);
	const encoded = secret.slice('whsec_'.length);
	assert.equal(Buffer.from(encoded, 'base64').toString('base64'), encoded);
	assert.equal(Buffer.from(encoded, 'base64').length, 32);
	assert.throws(() => generate(23));
	assert.deepEqual(seen, [32]);
	assert.throws(() => loadGenerator('generateStandardWebhooksSecret')(32));
});

test('readCopyValue trims secrets only when requested and secure-inputs never falls back to Math.random', () => {
	assert.equal(
		readCopyValue({
			value: '  exact-manual-webhook-secret  ',
			dataset: { copyValue: 'trim' },
		}),
		'exact-manual-webhook-secret'
	);
	assert.equal(
		readCopyValue({ value: '  keep-spaces  ', dataset: {} }),
		'  keep-spaces  '
	);
	assert.doesNotMatch(source, /Math\.random/);
});

test('copyToClipboard failure keeps masked secret masked and emits secret-free status text', async () => {
	const clipboardStates = new WeakMap();
	const resetClipboard = loadFunction(source, 'resetClipboard', {
		clipboardStates,
		window: { clearTimeout() {} },
	});
	const copyToClipboard = loadFunction(source, 'copyToClipboard', {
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

	const input = makeEl({
		type: 'password',
		value: `synthetic-${'x'.repeat(24)}`,
		dataset: { copyValue: 'trim' },
	});
	const status = makeEl({
		dataset: {
			copiedMessage: 'Secret copied.',
			copyFailedMessage: 'Clipboard failed; copy manually.',
			copyMaskedFailedMessage:
				'Clipboard failed; choose Show secret, then copy manually.',
		},
	});
	const root = {
		querySelector: (sel) => (sel === '[data-copy-value]' ? input : status),
	};
	const button = makeEl(
		{ closest: () => root },
		{ 'aria-label': 'Copy secret' }
	);

	await copyToClipboard(button);
	assert.equal(input.type, 'password');
	assert.equal(
		status.textContent,
		'Clipboard failed; choose Show secret, then copy manually.'
	);
	assert.equal(status.textContent.includes(input.value), false);
});

test('initGeneratedSecretTools preserves existing secret on generation failure and emits secret-free status', () => {
	const initGeneratedSecretTools = loadFunction(
		source,
		'initGeneratedSecretTools',
		{
			readCopyValue,
			resetClipboard() {},
			initSecretVisibility: loadFunction(source, 'initSecretVisibility'),
			generateSecureBase64Url() {
				throw new Error('csprng unavailable');
			},
		}
	);

	const existingSecret = `existing-${'y'.repeat(24)}`;
	const input = makeEl({
		type: 'password',
		value: existingSecret,
		dataset: { copyValue: 'trim' },
	});
	const status = makeEl({
		dataset: {
			generatedMessage: 'Secret generated.',
			generationFailedMessage: 'Secure generation unavailable.',
		},
	});
	const tools = initGeneratedSecretTools({
		input,
		visibility: makeEl(
			{ dataset: { showLabel: 'Show secret', hideLabel: 'Hide secret' } },
			{ 'aria-label': 'Show secret' }
		),
		visibilityIcon: makeEl(),
		generate: makeEl(),
		copy: makeEl(),
		status,
		byteLength: 48,
	});

	assert.equal(tools.generate(), false);
	assert.equal(input.value, existingSecret);
	assert.equal(input.type, 'password');
	assert.equal(status.textContent, 'Secure generation unavailable.');
	assert.equal(status.textContent.includes(input.value), false);
});
