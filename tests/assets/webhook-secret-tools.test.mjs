import assert from 'node:assert/strict';
import { Buffer } from 'node:buffer';
import fs from 'node:fs';
import test from 'node:test';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster-secure-inputs.js', import.meta.url),
	'utf8'
);

function loadFunction(name, dependencies = {}) {
	const signature = `\tfunction ${name}(`;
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
