import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster-secure-inputs.js', import.meta.url),
	'utf8'
);

function loadBlueprintPasswordValidator() {
	const signature = 'function isAcceptableBlueprintPassword(';
	const start = source.indexOf(signature);
	assert.notEqual(
		start,
		-1,
		'isAcceptableBlueprintPassword helper must exist.'
	);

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
	assert.notEqual(
		end,
		-1,
		'isAcceptableBlueprintPassword helper must be complete.'
	);

	return Function(
		'window',
		`"use strict"; return (${source.slice(start, end)});`
	)({ TextEncoder });
}

const isAcceptableBlueprintPassword = loadBlueprintPasswordValidator();

test('isAcceptableBlueprintPassword enforces length, UTF-8 byte ceiling, distinct character count, and control-char exclusion', () => {
	const rejected = [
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
	];

	for (const candidate of rejected) {
		assert.equal(
			isAcceptableBlueprintPassword(candidate),
			false,
			`Expected rejection for ${JSON.stringify(candidate)}`
		);
	}

	const accepted = [
		'correct-horse-battery-staple',
		'0123456789abcdefghij',
		'0123456789'.repeat(25) + 'abcdef',
	];

	for (const candidate of accepted) {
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
