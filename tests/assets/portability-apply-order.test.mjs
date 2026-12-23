import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster-portability.js', import.meta.url),
	'utf8'
);

function extractHelper(name) {
	const signature = `function ${name}(`;
	const start = source.indexOf(signature);
	assert.notEqual(start, -1, `Helper ${name} must exist.`);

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
	assert.notEqual(end, -1, `Helper ${name} must be balanced.`);

	return Function(`"use strict"; return (${source.slice(start, end)});`)();
}

const orderRowsForApply = extractHelper('orderRowsForApply');

const row = (id, applyOrder) => ({
	id,
	getAttribute(name) {
		return name === 'data-portability-apply-order' ? applyOrder : null;
	},
});

test('orderRowsForApply applies parent themes before child themes whose folder sorts earlier', () => {
	const ordered = orderRowsForApply([
		row('acme-child', '1'),
		row('storefront', '0'),
	]);

	assert.deepEqual(
		ordered.map((entry) => entry.id),
		['storefront', 'acme-child']
	);
});

test('orderRowsForApply preserves relative order for independent, missing, or malformed order attributes', () => {
	const ordered = orderRowsForApply([
		row('alpha-plugin', '0'),
		row('a-grandchild', '4'),
		row('b-independent', '1'),
		row('m-parent', '3'),
		row('z-grandparent', '2'),
		row('missing-order', null),
		row('malformed-order', 'bad'),
	]);

	assert.deepEqual(
		ordered.map((entry) => entry.id),
		[
			'alpha-plugin',
			'b-independent',
			'z-grandparent',
			'm-parent',
			'a-grandchild',
			'missing-order',
			'malformed-order',
		]
	);
});
