import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

const css = fs.readFileSync(
	new URL(
		'../../assets/ran-booster/20-repository-picker.css',
		import.meta.url
	),
	'utf8'
);
const source = fs.readFileSync(
	new URL('../../assets/ran-booster-repository-picker.js', import.meta.url),
	'utf8'
);

function loadFunction(name) {
	const signature = `\tfunction ${name}(`;
	const start = source.indexOf(signature);

	assert.notEqual(start, -1, `The shared ${name} function must exist.`);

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

	assert.notEqual(end, -1, `The shared ${name} function must be complete.`);

	return Function(`"use strict"; return (${source.slice(start, end)});`)();
}

test('inline repository lookup panel uses tinted surface, one-line toolbar, and stacked boxed rows', () => {
	assert.doesNotMatch(css, /\.ran-booster-repository-picker-modal/);
	assert.doesNotMatch(css, /\.ran-booster-repository-picker-portal/);
	assert.doesNotMatch(css, /body\.ran-booster-repository-picker-open/);
	assert.match(
		css,
		/\.ran-booster-repository-picker\s*\{[^}]*border:\s*1px solid var\(--ran-booster-border\);[^}]*background:\s*var\(--ran-booster-surface-subtle\);/s
	);
	assert.match(
		css,
		/\.ran-booster-repository-picker__toolbar\s*\{[^}]*display:\s*flex;[^}]*align-items:\s*center;[^}]*justify-content:\s*space-between;/s
	);
	assert.match(
		css,
		/\.ran-booster-repository-picker__list\s*\{[^}]*overflow-y:\s*auto;[^}]*max-block-size:\s*min\(368px,\s*42vh\);[^}]*flex-direction:\s*column;/s
	);
	assert.match(
		css,
		/\.ran-booster-repository-picker__repository\s*\{[^}]*min-block-size:\s*46px;[^}]*flex-direction:\s*column;[^}]*align-items:\s*flex-start;[^}]*border:\s*1px solid var\(--ran-booster-border\);[^}]*background:\s*var\(--ran-booster-surface\);/s
	);
	assert.doesNotMatch(
		css,
		/\.ran-booster-repository-picker__list:empty\s*\{[^}]*display:\s*none;/s
	);
	assert.match(
		css,
		/\.ran-booster-admin\s+\.ran-booster-settings-field\s+\.ran-booster-repository-field\.ran-booster-repository-field--readonly\s*\{[^}]*grid-template-columns:\s*minmax\(0,\s*1fr\);/s
	);
});

test('repository filter stays in flow and disables while results are unavailable', () => {
	assert.doesNotMatch(
		source,
		/filter\.setAttribute\(['"]hidden['"],\s*['"]hidden['"]\)/
	);
	assert.doesNotMatch(source, /filter\.removeAttribute\(['"]hidden['"]\)/);
	assert.match(source, /els\.search\.disabled\s*=\s*true/);
	assert.match(source, /els\.search\.disabled\s*=\s*count === 0/);
});

test('repository picker keeps its striped loading indicator in the layout', () => {
	assert.match(
		css,
		/\.ran-booster-repository-picker__list::before\s*\{[^}]*block-size:\s*3px;[^}]*background-image:\s*repeating-linear-gradient\([^}]*content:\s*"";[^}]*opacity:\s*0;/s
	);
	assert.match(
		css,
		/\.ran-booster-repository-picker__list\.is-checking::before\s*\{[^}]*animation:\s*ran-booster-update-stripes 0\.8s linear infinite;[^}]*opacity:\s*1;/s
	);
	assert.match(
		css,
		/@media \(prefers-reduced-motion:\s*reduce\)\s*\{[^}]*\.ran-booster-repository-picker__list::before\s*\{[^}]*animation:\s*none;[^}]*transition:\s*none;/s
	);
	assert.doesNotMatch(
		source,
		/createElement\(['"](?:div|span)['"]\).*loading/i
	);
});

test('repository picker loading state toggles the stable host and busy state', () => {
	const setLoading = loadFunction('setRepositoryPickerLoading');
	const classes = new Set();
	const attributes = new Map();
	const list = {
		classList: {
			toggle(name, enabled) {
				if (enabled) {
					classes.add(name);
				} else {
					classes.delete(name);
				}
			},
		},
		setAttribute(name, value) {
			attributes.set(name, value);
		},
	};

	setLoading(list, true);

	assert.equal(classes.has('is-checking'), true);
	assert.equal(attributes.get('aria-busy'), 'true');

	setLoading(list, false);

	assert.equal(classes.has('is-checking'), false);
	assert.equal(attributes.get('aria-busy'), 'false');
	assert.match(
		source,
		/setRepositoryPickerLoading\(els\.list,\s*true\);[\s\S]*postHtmxFragment\(/
	);
});

test('branch field row stretches inline on desktop and wraps cleanly on narrow viewports', () => {
	const packageSettingsCss = fs.readFileSync(
		new URL(
			'../../assets/ran-booster/65-package-settings.css',
			import.meta.url
		),
		'utf8'
	);

	assert.match(
		css,
		/\.ran-booster-branch-field__row\s*\{[^}]*display:\s*flex;[^}]*flex-wrap:\s*wrap;[^}]*align-items:\s*stretch;/s
	);
	assert.match(
		css,
		/\.ran-booster-branch-field__row\s+\.ran-booster-branch-input\s*\{[^}]*flex:\s*1 1 10rem;[^}]*min-inline-size:\s*0;[^}]*max-inline-size:\s*none;/s
	);
	assert.match(
		css,
		/\.ran-booster-branch-field__row\s+\.ran-wp-ui-button\s*\{[^}]*flex:\s*0 0 auto;/s
	);
	assert.match(
		packageSettingsCss,
		/@media screen and \(max-width:\s*782px\)\s*\{[\s\S]*\.ran-booster-admin\s+\.ran-booster-settings-field\s+\.ran-booster-branch-field__row\s+\.ran-booster-branch-input\s*\{\s*flex-basis:\s*100%;\s*\}/s
	);
});
