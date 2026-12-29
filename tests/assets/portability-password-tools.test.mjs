import assert from 'node:assert/strict';
import test from 'node:test';
import { loadFunction, readAsset } from './helpers.mjs';

const source = readAsset('ran-booster-secure-inputs.js');
const isAcceptableBlueprintPassword = loadFunction(
	source,
	'isAcceptableBlueprintPassword',
	{ window: { TextEncoder } }
);

test('isAcceptableBlueprintPassword enforces length, UTF-8 byte ceiling, distinct character count, and control-char exclusion', () => {
	for (const candidate of [
		null,
		undefined,
		12345678901234567890,
		'',
		'too-short',
		'1234567890123456789',
		'aaaaaaaaaabbbbbbbbbb',
		'12345678912345678912',
		'correct-horse-battery\x00staple',
		'correct-horse-battery\x1fstaple',
		'correct-horse-battery\x7fstaple',
		'abcdefghij'.repeat(26),
		'abcdefghij' + '😀'.repeat(255),
	]) {
		assert.equal(
			isAcceptableBlueprintPassword(candidate),
			false,
			`Expected rejection for ${JSON.stringify(candidate)}`
		);
	}

	for (const candidate of [
		'correct-horse-battery-staple',
		'0123456789abcdefghij',
		'0123456789'.repeat(25) + 'abcdef',
	]) {
		assert.equal(
			isAcceptableBlueprintPassword(candidate),
			true,
			`Expected acceptance for ${JSON.stringify(candidate)}`
		);
	}
});

test('portability password generation initializes without weak Math.random fallback', () => {
	assert.match(source, /\t\tinitPortabilityPasswordTools\(\);/);
	assert.doesNotMatch(source, /Math\.random/);
});
