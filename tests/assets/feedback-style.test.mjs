import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

const read = (path) =>
	fs.readFileSync(new URL(`../../assets/${path}`, import.meta.url), 'utf8');
const css = read('ran-booster/15-enhanced-mutations.css');
const foundations = read('ran-booster/00-foundations.css');
const tokens = read('lib/ran-booster-wpds-tokens.css');
const hostSource = read('ran-booster-feedback.js');
const INTENTS = ['success', 'info', 'error', 'warning'];

// Every rule of the host, with its at-rule wrapper kept so media blocks count.
const hostCss = css
	.slice(css.lastIndexOf('/*', css.indexOf('The one snackbar host')))
	.replace(/\/\*[\s\S]*?\*\//g, '')
	.split(/\n(?=\S)/)
	.join('\n');
const rules = [...hostCss.matchAll(/([^{}]+)\{([^{}]*)\}/g)].map((match) => ({
	selector: match[1].replace(/\s+/g, ' ').trim(),
	body: match[2],
}));
const rule = (pattern) =>
	rules.filter(({ selector }) => pattern.test(selector));
const listRules = rule(/^\.ran-booster-snackbar-list$/);
// The base list rule and the one inside the 782px media query, told apart by content, not by order.
const list = listRules.find(({ body }) => /position:\s*fixed/.test(body));
const mobileList = listRules.find(({ body }) => /inset-inline:/.test(body));

const matchAll = (text, patterns) =>
	patterns.forEach((pattern) => assert.match(text, pattern));
const omitAll = (text, patterns) =>
	patterns.forEach((pattern) => assert.doesNotMatch(text, pattern));

function token(name) {
	const match = tokens.match(new RegExp(`wpds-${name}:\\s*(#[0-9a-f]+)`));
	assert.ok(match, `wpds-${name} must exist in the bundled tokens`);
	return match[1];
}

function luminance(hex) {
	const full =
		hex.length === 4
			? `#${hex[1]}${hex[1]}${hex[2]}${hex[2]}${hex[3]}${hex[3]}`
			: hex;
	const channels = [1, 3, 5].map((index) => {
		const value = parseInt(full.slice(index, index + 2), 16) / 255;
		return value <= 0.03928
			? value / 12.92
			: ((value + 0.055) / 1.055) ** 2.4;
	});
	return 0.2126 * channels[0] + 0.7152 * channels[1] + 0.0722 * channels[2];
}

function contrast(a, b) {
	const [light, dark] = [luminance(a), luminance(b)].sort((x, y) => y - x);
	return (light + 0.05) / (dark + 0.05);
}

const page = foundations.match(
	/--ran-booster-color-neutral-100:\s*(#[0-9a-f]+)/
)[1];

// The tokens each snackbar tone maps to, read back from the CSS so a changed mapping is measured, not assumed.
function toneTokens(tone) {
	const selectorPattern =
		tone === 'default'
			? /^\.ran-booster-snackbar$/
			: new RegExp(`^\\.ran-booster-snackbar--${tone}$`);
	const block = rule(selectorPattern).find(({ body }) =>
		/--ran-booster-snackbar-surface:/.test(body)
	).body;
	const used = (name) =>
		block.match(
			new RegExp(
				`--ran-booster-snackbar-${name}:\\s*var\\(\\s*--wpds-([a-z-]+)`
			)
		)[1];
	return {
		surface: used('surface'),
		stroke: used('stroke'),
		text: used('text'),
		icon: used('icon'),
	};
}

test('the host retires wp-components selectors and uses logical properties only for RTL mirroring', () => {
	assert.doesNotMatch(css, /\.components-snackbar|!important/);
	assert.doesNotMatch(
		hostSource,
		/wp\.components|SnackbarList|components-snackbar/
	);
	const physical =
		/(^|[\s;{])(left|right|margin-left|margin-right|padding-left|padding-right|border-left|border-right|border-top-left-radius|border-top-right-radius)\s*:|text-align:\s*(left|right)|float:/;
	for (const { selector, body } of rules) {
		assert.doesNotMatch(body, physical, selector);
	}
	assert.doesNotMatch(css, /--ran-booster-snackbar-center/);
	assert.doesNotMatch(
		hostSource,
		/snackbar-center|getBoundingClientRect\(\)\.left/
	);
});

test('the list sits at the bottom of the viewport, centres in the Booster frame, and stacks at 782px', () => {
	const [host] = rule(/^\.ran-booster-snackbar-host$/);

	// The host measures the frame as a size container; a start margin centres the fixed list with no JS measurement.
	matchAll(host.body, [
		/container-type:\s*inline-size/,
		/inline-size:\s*100%/,
	]);
	// Containment, transform or filter on the host would make it the containing block of the fixed list and anchor it to the page.
	omitAll(host.body, [
		/(^|[\s;])(contain|transform|filter|backdrop-filter|perspective)\s*:|will-change:\s*[^;]*transform/,
		/max-inline-size|margin|padding/,
	]);

	matchAll(list.body, [
		/position:\s*fixed/,
		/display:\s*flex/,
		/justify-content:\s*center/,
		/inset-block-end:/,
		/env\(safe-area-inset-bottom\)/,
		/--ran-booster-snackbar-size:\s*min\(\s*600px,\s*100cqi\s*-\s*2\s*\*\s*var\(--ran-booster-snackbar-gutter\)/,
		/inline-size:\s*var\(--ran-booster-snackbar-size\)/,
		/margin-inline-start:\s*calc\(\s*\(\s*100cqi\s*-\s*var\(--ran-booster-snackbar-size\)\s*\)\s*\/\s*2\s*\)/,
		// The cap holds where container query units are unsupported.
		/max-inline-size:\s*600px/,
		/--ran-booster-snackbar-gutter:\s*max\(\s*var\(--ran-booster-space-16\),\s*env\(safe-area-inset-left\),\s*env\(safe-area-inset-right\)/,
		/pointer-events:\s*none/,
	]);
	assert.doesNotMatch(
		list.body,
		/overflow/,
		'Overflow would clip the focus ring.'
	);
	omitAll(list.body, [
		/inset-inline(-start)?\s*:/,
		/(^|[\s;])(top|bottom)\s*:/,
	]);

	// The host mounts in the per-screen width frame; no fixed frame width is copied into the toast rules.
	assert.match(
		hostSource,
		/querySelector\(\s*'\.wrap\.ran-booster-admin'\s*\)[\s\S]*?\.append\(host\)/
	);
	matchAll(foundations, [
		/\.ran-booster-admin\s*\{[^}]*max-inline-size:\s*var\(--ran-booster-width-standard\)/,
		/\.ran-booster-admin--wide-collection\s*\{[^}]*max-inline-size:\s*var\(--ran-booster-width-wide\)/,
	]);
	assert.doesNotMatch(hostCss, /1050|1400|width-(standard|wide)/);

	assert.match(hostCss, /@media \(max-width: 782px\)/);
	matchAll(mobileList.body, [
		/--ran-booster-snackbar-size:\s*min\(\s*600px,\s*100%\s*-\s*2\s*\*\s*var\(--ran-booster-snackbar-gutter\)/,
		/inset-inline:\s*0/,
		/margin-inline:\s*auto/,
	]);
	assert.doesNotMatch(mobileList.body, /100vw|cqi|margin-inline-start/);
	assert.doesNotMatch(
		mobileList.body,
		/(^|[\s;])(left|right)\s*:/,
		'Logical offsets only.'
	);

	const z = Number(list.body.match(/z-index:\s*(\d+)/)[1]);
	const modal = Number(
		foundations.match(/--ran-booster-layer-modal:\s*(\d+)/)[1]
	);
	assert.ok(z > 0 && z < modal);
});

test('each intent maps to bundled WPDS tokens with zero literals and matches host classes', () => {
	assert.deepEqual(toneTokens('default'), {
		surface: 'color-background-surface-neutral-strong',
		stroke: 'color-stroke-interactive-neutral-strong',
		text: 'color-foreground-content-neutral',
		icon: 'color-foreground-content-neutral-weak',
	});
	// Every intent (including info, matching inline Notice info blue) maps symmetrically onto its WPDS surface/stroke/content tokens.
	for (const intent of INTENTS) {
		assert.deepEqual(toneTokens(intent), {
			surface: `color-background-surface-${intent}-weak`,
			stroke: `color-stroke-surface-${intent}-strong`,
			text: `color-foreground-content-${intent}`,
			icon: `color-foreground-content-${intent}-weak`,
		});
		assert.match(hostSource, /ran-booster-snackbar--\$\{item\.intent\}/);
		assert.equal(rule(new RegExp(`--${intent}$`)).length, 1, intent);
	}
	assert.match(
		hostSource,
		/const INTENTS = \['success', 'info', 'error', 'warning'\]/
	);
	for (const { selector, body } of rules) {
		assert.doesNotMatch(body, /#[0-9a-f]{3,8}\b|rgba?\(/i, selector);
	}
	const base = rule(/^\.ran-booster-snackbar$/).find(({ body }) =>
		/--ran-booster-snackbar-surface:/.test(body)
	);
	matchAll(base.body, [
		/background:\s*var\(--ran-booster-snackbar-surface\)/,
		/color:\s*var\(--ran-booster-snackbar-text\)/,
		/pointer-events:\s*auto/,
	]);
	for (const name of new Set(hostCss.match(/--wpds-[a-z-]+/g))) {
		assert.match(tokens, new RegExp(`${name}:`), `${name} is bundled`);
	}
});

test('text, icon, border and focus meet WCAG AA on default and every intent', () => {
	const measured = {};
	for (const tone of ['default', ...INTENTS]) {
		const { surface, stroke, text, icon } = toneTokens(tone);
		const background = token(surface);
		measured[tone] = {
			text: contrast(token(text), background),
			icon: contrast(token(icon), background),
			boundaryOnPage: contrast(token(stroke), page),
			boundaryOnSurface: contrast(token(stroke), background),
			focus: contrast(token('color-stroke-focus'), background),
		};
		assert.ok(measured[tone].text >= 4.5, `${tone} text`);
		assert.ok(measured[tone].icon >= 3, `${tone} icon`);
		assert.ok(measured[tone].boundaryOnPage >= 3, `${tone} border`);
		assert.ok(measured[tone].boundaryOnSurface >= 3, `${tone} border`);
		assert.ok(measured[tone].focus >= 3, `${tone} focus ring`);
	}
	assert.ok(measured.success.text > 15 && measured.warning.text > 15);
});

test('reduced motion, zero opacity animation, forced colours, focus rings, 24px targets, and icon layout hold', () => {
	// Never animate opacity so contrast stays >= 4.5:1 from first paint.
	assert.doesNotMatch(hostCss, /opacity\s*:/);
	assert.match(
		css,
		/@media\s*\(prefers-reduced-motion:\s*reduce\)\s*\{\s*\.ran-booster-snackbar\s*\{[^}]*animation:\s*none;[^}]*transition:\s*none;/s
	);

	const base = rule(/^\.ran-booster-snackbar$/).find(({ body }) =>
		/border:\s*1px/.test(body)
	);
	assert.match(
		base.body,
		/border:\s*1px solid var\(--ran-booster-snackbar-stroke\)/
	);

	const forcedBlock = css.match(
		/@media \(forced-colors: active\)\s*\{\s*\.ran-booster-snackbar\s*\{([\s\S]*?)\n\}/
	);
	assert.ok(forcedBlock, 'A forced-colors block exists.');
	matchAll(forcedBlock[1], [
		/border-color:\s*CanvasText/,
		/background:\s*Canvas/,
		/color:\s*CanvasText/,
		/color:\s*LinkText/,
		/outline-color:\s*Highlight/,
	]);

	matchAll(
		rule(/^\.ran-booster-snackbar :is\(a, button\):focus-visible$/)[0].body,
		[
			/outline:\s*var\(--wpds-border-width-focus\)\s*solid\s*var\(--wpds-color-stroke-focus\)/,
			/outline-offset:\s*2px/,
		]
	);
	matchAll(rule(/^\.ran-booster-snackbar :is\(a, button\)$/)[0].body, [
		/min-inline-size:\s*var\(--wpds-dimension-size-sm\)/,
		/min-block-size:\s*var\(--wpds-dimension-size-sm\)/,
		/color:\s*var\(--ran-booster-snackbar-text\)/,
	]);
	assert.match(tokens, /--wpds-dimension-size-sm:\s*24px/);

	matchAll(rule(/^\.ran-booster-snackbar__icon$/)[0].body, [
		/color:\s*var\(--ran-booster-snackbar-icon\)/,
	]);
	matchAll(rule(/\.ran-wp-ui-notice__icon$/)[0].body, [
		/inline-size:\s*var\(--wpds-dimension-size-sm\)/,
		/block-size:\s*var\(--wpds-dimension-size-sm\)/,
		/color:\s*inherit/,
	]);
});

test('static FeedbackFlash holds first paint under body.js with a zero-motion failsafe and leaves no-js and [hidden] intact', () => {
	const primitives = read('ran-booster/25-admin-primitives.css').replace(
		/\/\*[\s\S]*?\*\//g,
		''
	);
	const holdRule = primitives.match(
		/body\.js:not\(\.ran-booster-feedback-ready\)\s+\.ran-booster-feedback:not\(\[hidden\]\)\s*\{([^}]*)\}/
	);
	assert.ok(
		holdRule,
		'First-paint hold rule for .ran-booster-feedback must exist under body.js.'
	);
	matchAll(holdRule[1], [
		/position:\s*absolute/,
		/overflow:\s*hidden/,
		/inline-size:\s*0/,
		/block-size:\s*0/,
		/visibility:\s*hidden/,
		/pointer-events:\s*none/,
		/animation:\s*ran-booster-feedback-reveal\s+0s\s+step-end\s+\d+(?:\.\d+)?s\s+forwards/,
	]);
	omitAll(holdRule[1], [
		/display:\s*none/,
		/(^|[\s;])(left|right|width|height)\s*:/,
	]);

	const keyframes = primitives.match(
		/@keyframes\s+ran-booster-feedback-reveal\s*\{\s*to\s*\{([^}]*)\}\s*\}/
	);
	assert.ok(keyframes, 'Discrete script-load failsafe keyframes must exist.');
	matchAll(keyframes[1], [
		/position:\s*static/,
		/overflow:\s*visible/,
		/inline-size:\s*auto/,
		/block-size:\s*auto/,
		/visibility:\s*visible/,
		/pointer-events:\s*auto/,
	]);
	omitAll(keyframes[1], [/(^|[\s;])(left|right|width|height)\s*:/]);

	// No-JS renders immediately and reduced-motion never disables the failsafe reveal.
	assert.doesNotMatch(primitives, /body\.no-js[^{]*\.ran-booster-feedback/);
	assert.doesNotMatch(
		primitives,
		/prefers-reduced-motion[\s\S]*ran-booster-feedback/
	);
});

test('dialog portal sets --wp-ui-tooltip-z-index above the modal layer without wp-components', () => {
	const primitives = read('ran-booster/25-admin-primitives.css').replace(
		/\/\*[\s\S]*?\*\//g,
		''
	);
	const portalRule = primitives.match(
		/\.ran-booster-ui-dialog-portal\s*\{([^}]*)\}/
	);
	assert.ok(portalRule, '.ran-booster-ui-dialog-portal rule must exist.');
	matchAll(portalRule[1], [
		/--wp-ui-dialog-z-index:\s*var\(--ran-booster-layer-modal\)/,
		/--wp-ui-tooltip-z-index:\s*calc\(var\(--ran-booster-layer-modal\)\s*\+\s*1\)/,
	]);
});
