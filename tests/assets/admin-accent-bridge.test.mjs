import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

const assetsDirectory = new URL('../../assets/', import.meta.url);
const read = (path) => fs.readFileSync(new URL(path, assetsDirectory), 'utf8');
const foundations = read('ran-booster/00-foundations.css');

const STRING_OR_COMMENT =
	/'(?:\\.|[^'\\])*'|"(?:\\.|[^"\\])*"|`(?:\\.|[^`\\])*`|\/\*[\s\S]*?\*\/|\/\/[^\n]*/g;
const STATIC_CONCAT =
	/(['"`])((?:\\.|(?!\1)[^\\])*)\1\s*\+\s*(['"`])((?:\\.|(?!\3)[^\\])*)\3/g;
const STRING_LITERAL = /(['"`])((?:\\.|(?!\1)[^\\])*)\1/g;
const PORTAL_CLASS =
	/(?<![a-z0-9_.-])(ran-booster-(?:[a-z]+-)*portal)(?![a-z0-9_-])/g;

/**
 * Find body-mounted Booster portal root classes referenced by script source
 * across className, classList.add, setAttribute, object properties, template
 * literals, static string concatenation, and middle-less ran-booster-portal.
 * Regex literals are not tokenized separately, so a regex literal containing
 * quotes on the same line as a portal class string is outside this static scan.
 *
 * @param {string} source JavaScript source text.
 * @return {string[]} Unique CSS class selectors (e.g. '.ran-booster-ui-dialog-portal').
 */
const findPortalRoots = (source) => {
	const withoutComments = source.replace(STRING_OR_COMMENT, (token) =>
		token.startsWith('//') || token.startsWith('/*') ? '' : token
	);
	let collapsed = withoutComments;
	let previous;
	do {
		previous = collapsed;
		collapsed = collapsed.replace(
			STATIC_CONCAT,
			(match, q1, left, q2, right) => {
				if (
					(q1 === '`' && left.includes('${')) ||
					(q2 === '`' && right.includes('${'))
				) {
					return match;
				}
				return JSON.stringify(left + right);
			}
		);
	} while (collapsed !== previous);

	const found = new Set();
	for (const [, , content] of collapsed.matchAll(STRING_LITERAL)) {
		for (const [, name] of content.matchAll(PORTAL_CLASS)) {
			found.add(`.${name}`);
		}
	}
	return [...found];
};

// Every body-mounted Booster portal is a bridge root, found from the scripts.
const portals = [
	...new Set(
		fs
			.readdirSync(assetsDirectory)
			.filter((file) => file.endsWith('.js'))
			.flatMap((file) => findPortalRoots(read(file)))
	),
];
const BRAND_ROOTS = ['.ran-booster-admin', ...portals];

const bridge = (() => {
	const start = foundations.indexOf(`${BRAND_ROOTS[0]},\n`);
	assert.notEqual(start, -1, 'The brand bridge rule must exist.');
	return foundations.slice(start, foundations.indexOf('\n}', start) + 2);
})();

const switchBrandOverride = (() => {
	const selector = '.ran-booster-admin [data-ran-booster-ui-switch] {';
	const start = foundations.indexOf(selector);
	assert.notEqual(
		start,
		-1,
		'The checked Switch WPDS brand-blue override must exist in 00-foundations.css.'
	);
	return foundations.slice(start, foundations.indexOf('\n}', start) + 2);
})();

const mapped = Object.fromEntries(
	[...bridge.matchAll(/(--wpds-color-[a-z-]+):\s*var\(([\s\S]*?)\);/g)].map(
		(match) => [match[1], match[2].replace(/\s+/g, ' ').trim()]
	)
);

test('every body-mounted portal is found and is a bridge root', () => {
	assert.deepEqual(portals, ['.ran-booster-ui-dialog-portal']);
	assert.equal(
		portals.includes('.ran-booster-repository-picker-portal'),
		false
	);
});

test('portal-root scanner catches classList, setAttribute, properties, templates, concatenation, and middle-less names', () => {
	const fixture = `
		// ran-booster-comment-portal
		/* ran-booster-block-comment-portal */
		el.className = 'ran-booster-ui-dialog-portal';
		el.classList.add('is-open', 'ran-booster-classlist-portal');
		el.setAttribute('class', 'ran-booster-attr-portal extra');
		const props = { className: "ran-booster-prop-portal" };
		node.className = \`ran-booster-template-portal \${state}\`;
		other.className = 'ran-booster-' + 'concat-' + "portal";
		bare.className = 'ran-booster-portal';
		child.className = 'ran-booster-ui-dialog-portal__content';
		doc.querySelector('.ran-booster-selector-only-portal');
	`;
	assert.deepEqual(findPortalRoots(fixture).sort(), [
		'.ran-booster-attr-portal',
		'.ran-booster-classlist-portal',
		'.ran-booster-concat-portal',
		'.ran-booster-portal',
		'.ran-booster-prop-portal',
		'.ran-booster-template-portal',
		'.ran-booster-ui-dialog-portal',
	]);
});

test('the bridge is scoped to Booster roots only', () => {
	const selector = bridge.slice(0, bridge.indexOf('{'));
	assert.deepEqual(
		selector
			.split(',')
			.map((part) => part.trim())
			.sort(),
		[...BRAND_ROOTS].sort()
	);
});

test('the bridge maps every brand token the Button and focus ring read', () => {
	const suffixes = [
		'background-interactive-brand-strong',
		'background-interactive-brand-strong-active',
		'background-interactive-brand-weak-active',
		'foreground-interactive-brand',
		'foreground-interactive-brand-active',
		'foreground-interactive-brand-strong',
		'foreground-interactive-brand-strong-active',
		'stroke-focus',
		'stroke-interactive-brand',
		'stroke-interactive-brand-active',
	];
	assert.deepEqual(
		Object.keys(mapped)
			.map((name) => name.replace(/^--wpds-color-/, ''))
			.sort(),
		suffixes
	);
});

test('every mapping is an overridable Booster brand token defaulting to the admin colour', () => {
	for (const [name, value] of Object.entries(mapped)) {
		assert.match(value, /^--ran-booster-brand-action(-[a-z]+)?, /, name);
		assert.ok(
			/var\(--wp-admin-theme-color(-darker-(10|20))?\)$/.test(value) ||
				/, var\(--ran-booster-color-neutral-0\)$/.test(value) ||
				/^--ran-booster-brand-action-tint, color-mix\(/.test(value),
			`${name} must default to the WordPress admin colour or white.`
		);
	}
});

test('disabled and non-brand tokens are not bridged', () => {
	assert.doesNotMatch(
		Object.keys(mapped).join(' '),
		/-disabled|neutral|error/
	);
});

test('checked Switch hosts restore WPDS default blue without altering Buttons or other brand tokens', () => {
	const declarations = [
		...switchBrandOverride.matchAll(
			/(--wpds-color-[a-z-]+):\s*var\(([\s\S]*?)\);/g
		),
	].map((match) => [
		match[1].replace(/^--wpds-color-/, ''),
		match[2].replace(/\s+/g, ' ').trim(),
	]);
	assert.deepEqual(declarations, [
		[
			'background-interactive-brand-strong',
			'--ran-booster-switch-checked-bg',
		],
	]);
	assert.ok(
		foundations.includes('--ran-booster-color-wpds-blue: #3858e9;'),
		'The WPDS brand-blue palette token must stay #3858e9.'
	);
	assert.ok(
		foundations.includes(
			'--ran-booster-switch-checked-bg: var(--ran-booster-color-wpds-blue);'
		),
		'The checked Switch background token must alias --ran-booster-color-wpds-blue.'
	);
});

test('no other Booster stylesheet sets a brand token outside the bridge and switch override', () => {
	const sheets = [
		...fs
			.readdirSync(new URL('ran-booster/', assetsDirectory))
			.map((file) => `ran-booster/${file}`),
		...fs
			.readdirSync(assetsDirectory)
			.filter((file) => file.endsWith('.css')),
	];
	for (const sheet of sheets) {
		const css = read(sheet)
			.replace(bridge, '')
			.replace(switchBrandOverride, '');
		assert.doesNotMatch(
			css,
			/--wpds-color-[a-z-]*(interactive-brand|stroke-focus)[a-z-]*:/,
			`${sheet} must not set a brand token; use the --ran-booster-brand-action-* seam.`
		);
	}
});

test('the bridge never reaches :root, html or body', () => {
	assert.doesNotMatch(
		foundations.replace(bridge, '').replace(switchBrandOverride, ''),
		/(^|\n)(:root|html|body)[^{]*\{[^}]*interactive-brand/
	);
	assert.doesNotMatch(bridge, /:root|html|body/);
	assert.doesNotMatch(switchBrandOverride, /:root|html|body/);
});

test('the secondary Button is the brand outline', () => {
	const buttons = fs.readFileSync(
		new URL('../../RAN/Admin/Component/ButtonClasses.php', import.meta.url),
		'utf8'
	);
	assert.match(
		buttons,
		/function secondary[^{]*\{\s*return self::for\( 'brand', 'outline'/
	);
});
