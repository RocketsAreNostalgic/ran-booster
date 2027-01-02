import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

const readCss = (relativePath) =>
	fs.readFileSync(new URL(relativePath, import.meta.url), 'utf8');
const boosterStylesheets = () => {
	const assetsDir = new URL('../../assets/', import.meta.url);
	return [
		...fs
			.readdirSync(assetsDir)
			.filter((name) => name.endsWith('.css'))
			.map((name) => new URL(name, assetsDir)),
		...fs
			.readdirSync(new URL('ran-booster/', assetsDir))
			.filter((name) => name.endsWith('.css'))
			.map((name) => new URL(`ran-booster/${name}`, assetsDir)),
	];
};
const matchAll = (css, patterns) =>
	patterns.forEach((pattern) => assert.match(css, pattern));
const matchPairs = (pairs) =>
	pairs.forEach(([css, pattern]) => assert.match(css, pattern));

const foundations = readCss('../../assets/ran-booster/00-foundations.css');
const buttons = readCss('../../assets/ran-booster/10-buttons.css');
const primitives = readCss('../../assets/ran-booster/25-admin-primitives.css');
const provider = readCss('../../assets/ran-booster/30-provider-cards.css');
const tables = readCss('../../assets/ran-booster/40-tables-and-pills.css');
const extensions = readCss('../../assets/ran-booster/55-extensions.css');
const packages = readCss('../../assets/ran-booster/60-packages.css');
const settings = readCss('../../assets/ran-booster/65-package-settings.css');
const onboarding = readCss('../../assets/ran-booster-onboarding.css');
const portability = readCss('../../assets/ran-booster-portability.css');
const releaseManagement = readCss(
	'../../assets/ran-booster-release-management.css'
);

function parseHex(hex) {
	const clean = hex.replace('#', '');
	const full =
		clean.length === 3
			? clean
					.split('')
					.map((char) => char + char)
					.join('')
			: clean;
	return [0, 2, 4].map((offset) =>
		parseInt(full.slice(offset, offset + 2), 16)
	);
}

function relativeLuminance(hex) {
	const [r, g, b] = parseHex(hex).map((channel) => {
		const srgb = channel / 255;
		return srgb <= 0.04045
			? srgb / 12.92
			: Math.pow((srgb + 0.055) / 1.055, 2.4);
	});
	return 0.2126 * r + 0.7152 * g + 0.0722 * b;
}

function contrastRatio(hexA, hexB) {
	const l1 = relativeLuminance(hexA);
	const l2 = relativeLuminance(hexB);
	return (Math.max(l1, l2) + 0.05) / (Math.min(l1, l2) + 0.05);
}

function extractTokenValue(css, tokenName) {
	const match = css.match(new RegExp(`${tokenName}:\\s*([^;]+);`));
	assert.ok(match, `Missing CSS custom property ${tokenName}`);
	return match[1].trim();
}

function resolveColorToken(css, tokenName) {
	let value = extractTokenValue(css, tokenName);
	while (value.startsWith('var(')) {
		const inner = value.match(/^var\((--[^,)]+)/);
		assert.ok(inner, `Unparseable var() expression: ${value}`);
		value = extractTokenValue(css, inner[1].trim());
	}
	return value;
}

/* [ids, classes/attributes/pseudo-classes, elements] */
function specificity(selector) {
	const flat = selector
		.replace(/\s+/g, ' ')
		.replace(/:not\(/g, '(')
		.replace(/:is\(|:where\(/g, '(');
	const ids = (flat.match(/#[\w-]+/g) || []).length;
	const classes = (flat.match(/\.[\w-]+|\[[^\]]*\]|:[a-z-]+(?!\()/g) || [])
		.length;
	const elements = (
		flat
			.replace(/\[[^\]]*\]|\.[\w-]+|#[\w-]+/g, ' ')
			.match(/(?:^|[\s>+~(])[a-z][\w-]*/g) || []
	).length;
	return [ids, classes, elements];
}

function outranks(a, b) {
	for (let i = 0; i < 3; i += 1) {
		if (a[i] !== b[i]) {
			return a[i] > b[i];
		}
	}
	return false;
}

test('status-ok, status-warning, and control-border tokens meet WCAG 2.2 AA contrast ratios', () => {
	for (const [token, background, minRatio, note = ''] of [
		['--ran-booster-status-ok', '#ffffff', 4.5],
		['--ran-booster-status-ok', '#f0f0f1', 4.5],
		['--ran-booster-status-warning', '#ffffff', 4.5],
		['--ran-booster-status-warning', '#f0f0f1', 4.5],
		['--ran-booster-control-border', '#ffffff', 4.5],
		['--ran-booster-control-border', '#e5f3ff', 3.0, ' hover/focus tint'],
	]) {
		const hex = resolveColorToken(foundations, token);
		assert.ok(
			contrastRatio(hex, background) >= minRatio,
			`${token} (${hex}) must meet ${minRatio.toFixed(1)}:1 on ${background}${note}`
		);
	}
	assert.match(
		primitives,
		/\.ran-booster-admin\s+:is\(\.ran-booster-choice-card,\s*\.ran-booster-portability__mode\)\s*\{[^}]*--_cc-border:\s*var\(--ran-booster-control-border\);/
	);
	assert.doesNotMatch(
		settings,
		/\.ran-booster-source-choice__radio\b/,
		'Retired .ran-booster-source-choice__radio rules must not remain in 65-package-settings.css.'
	);
	assert.doesNotMatch(
		settings,
		/\.ran-booster-source-choice\.is-selected\s*\{/,
		'Create-mode source choice selected framing is owned by .ran-booster-choice-card with zero padding/border-width shift.'
	);
});

test('flat RAN-DS 1.0 brand tokens, flattened surfaces, and aligned link blue meet WCAG 2.2 AA contracts', () => {
	assert.equal(
		extractTokenValue(foundations, '--ran-booster-brand-surface'),
		'#10364e'
	);
	assert.equal(
		extractTokenValue(foundations, '--ran-booster-brand-ink'),
		'#f2efe5'
	);
	assert.equal(
		extractTokenValue(foundations, '--ran-booster-brand-body'),
		'#d6e0e8'
	);
	assert.equal(
		extractTokenValue(foundations, '--ran-booster-brand-hover'),
		'rgb(242 239 229 / 14%)'
	);
	assert.equal(
		extractTokenValue(foundations, '--ran-booster-link'),
		'var(--ran-booster-color-blue-400)'
	);
	assert.equal(
		resolveColorToken(foundations, '--ran-booster-brand'),
		'#10364e'
	);

	const brandSurface = resolveColorToken(
		foundations,
		'--ran-booster-brand-surface'
	);
	for (const [token, background] of [
		['--ran-booster-brand-ink', brandSurface],
		['--ran-booster-brand-body', brandSurface],
		['--ran-booster-brand', '#ffffff'],
		['--ran-booster-link', '#ffffff'],
		['--ran-booster-link', '#f0f0f1'],
		['--ran-booster-link', '#f6f7f7'],
		['--ran-booster-link', '#f0f6fc'],
		['--ran-booster-link', '#e5f3ff'],
		['--ran-booster-link-strong', '#ffffff'],
		['--ran-booster-link-strong', '#f0f0f1'],
		['--ran-booster-link-strong', '#f6f7f7'],
		['--ran-booster-link-strong', '#f0f6fc'],
		['--ran-booster-link-strong', '#e5f3ff'],
	]) {
		const hex = resolveColorToken(foundations, token);
		assert.ok(
			contrastRatio(hex, background) >= 4.5,
			`${token} (${hex}) must meet 4.5:1 on ${background}`
		);
	}

	const retiredTokens = [
		'--ran-booster-shell-gradient-start',
		'--ran-booster-shell-gradient-end',
		'--ran-booster-welcome-cream',
		'--ran-booster-welcome-body',
		'--ran-booster-welcome-hover',
		'--ran-booster-color-blue-200',
		'--ran-booster-color-blue-600',
		'--ran-booster-accent',
	];
	for (const fileUrl of boosterStylesheets()) {
		const css = fs.readFileSync(fileUrl, 'utf8');
		for (const token of retiredTokens) {
			assert.equal(
				css.includes(token),
				false,
				`${fileUrl.pathname} must not reference retired token ${token}`
			);
		}
	}

	matchPairs([
		[
			foundations,
			/@media\s*\(forced-colors:\s*none\)\s*\{\s*\.ran-admin-shell\s*\{\s*background:\s*var\(--ran-booster-brand-surface\);\s*\}\s*\}/,
		],
		[
			foundations,
			/@media\s*\(forced-colors:\s*active\)\s*\{\s*\.ran-admin-shell\s*\{\s*background:\s*Canvas;\s*\}\s*\}/,
		],
		[
			onboarding,
			/\.ran-booster-admin\s+\.ran-booster-onboarding__welcome\s*\{[^}]*border:\s*1px solid var\(--ran-booster-brand-surface\);[^}]*background:\s*var\(--ran-booster-brand-surface\);[^}]*color:\s*var\(--ran-booster-brand-ink\);/,
		],
		[
			extensions,
			/\.ran-booster-extension-banner--fallback\s*\{[^}]*background:\s*var\(--ran-booster-brand-surface\);/,
		],
		[
			releaseManagement,
			/\.ran-booster-transition-card\.is-tone-mist\s+\.ran-booster-transition-card__icon--target\s*\{[^}]*background-color:\s*var\(--ran-booster-brand-surface\);/,
		],
		[
			releaseManagement,
			/\.ran-booster-transition-card\.is-tone-mist\s+\.ran-booster-transition-card__side--after\s+\.ran-booster-transition-card__label\s*\{[^}]*color:\s*var\(--ran-booster-brand-surface\);/,
		],
		[
			releaseManagement,
			/\.ran-booster-transition-card\.is-tone-mist\s+\.ran-booster-transition-card__choice:has\(input:checked\)\s*\{[^}]*border-color:\s*var\(--ran-booster-brand-surface\);/,
		],
	]);
	assert.doesNotMatch(releaseManagement, /#(?:10364e|1e4d6b|12395b)\b/i);
});

test('every var(--ran-booster-*) read across Booster stylesheets is defined or explicitly runtime-supplied', () => {
	const externallySupplied = new Set([
		// Runtime JS / PHP inline custom properties:
		'--ran-booster-shell-offset',
		'--ran-booster-proportion-weight',
		'--ran-booster-icon-brand-color',
		'--ran-booster-icon-secondary-color',
		'--ran-booster-identity-mark-bg',
		'--ran-booster-identity-mark-color',
		// Bounded choice-card add-on / consumer tinting seam (with fallbacks):
		'--ran-booster-choice-accent',
		'--ran-booster-choice-icon-bg',
		'--ran-booster-choice-icon-border',
		'--ran-booster-choice-icon-color',
		// Documented overridable admin-accent bridge seam (with fallbacks):
		'--ran-booster-brand-action',
		'--ran-booster-brand-action-active',
		'--ran-booster-brand-action-deep',
		'--ran-booster-brand-action-contrast',
		'--ran-booster-brand-action-tint',
	]);
	const defined = new Set();
	const referenced = new Map();

	for (const fileUrl of boosterStylesheets()) {
		const css = fs
			.readFileSync(fileUrl, 'utf8')
			.replace(/\/\*[\s\S]*?\*\//g, '');
		for (const [, name] of css.matchAll(
			/(--ran-booster-[a-z0-9-]+)\s*:/g
		)) {
			defined.add(name);
		}
		for (const [, name] of css.matchAll(
			/var\(\s*(--ran-booster-[a-z0-9-]+)/g
		)) {
			if (!referenced.has(name)) {
				referenced.set(name, []);
			}
			referenced.get(name).push(fileUrl.pathname.split('/').pop());
		}
	}

	const undefinedTokens = Object.fromEntries(
		[...referenced.entries()].filter(
			([name]) => !defined.has(name) && !externallySupplied.has(name)
		)
	);
	assert.deepEqual(
		undefinedTokens,
		{},
		'Every var(--ran-booster-*) must match a stylesheet definition or explicit runtime-supplied allowlist entry.'
	);
});

test('enhanced switch fallback hide rule matches span and label fallbacks and outranks .ran-booster-settings__switch', () => {
	const fallbackDisplaySelector =
		'.ran-booster-admin .ran-booster-settings__switch';
	const fallbackHiddenSelector =
		'.ran-booster-admin [data-ran-booster-ui-switch] > [data-ran-booster-ui-switch-fallback][hidden]';

	assert.match(
		settings,
		/\.ran-booster-admin\s+\.ran-booster-settings__switch\s*\{[^}]*display:\s*inline-flex;/
	);
	assert.match(
		settings,
		/\.ran-booster-admin\s+\[data-ran-booster-ui-switch\]\s*>\s*\[data-ran-booster-ui-switch-fallback\]\[hidden\]\s*\{\s*display:\s*none;\s*\}/
	);
	assert.ok(
		outranks(
			specificity(fallbackHiddenSelector),
			specificity(fallbackDisplaySelector)
		),
		'The [data-ran-booster-ui-switch-fallback][hidden] rule must outrank .ran-booster-settings__switch so enhanced General Settings switches never render twice.'
	);
});

test('forced-colors active rules preserve state indicators across buttons, tabs, rows, and source choices', () => {
	matchPairs([
		[
			buttons,
			/@media\s*\(forced-colors:\s*active\)[\s\S]*\.ran-wp-ui-button\.is-solid:not\(:disabled,\s*\[aria-disabled="true"\]\)/,
		],
		[
			primitives,
			/@media\s*\(forced-colors:\s*active\)[\s\S]*\.ran-booster-ui-dialog__tablist[\s\S]*\[role="tab"\]\[aria-selected="true"\]/,
		],
		[
			provider,
			/@media\s*\(forced-colors:\s*active\)[\s\S]*\.ran-booster-provider-receiver__tablist[\s\S]*\[role="presentation"\][\s\S]*border-block-end:\s*2px solid Highlight;/,
		],
		[
			provider,
			/@media\s*\(forced-colors:\s*active\)\s+and\s+\(hover:\s*hover\)[\s\S]*\.ran-booster-provider-receiver__tablist\s*>\s*\[role="tab"\]:not\(\[aria-selected="true"\],\s*\[data-disabled\]\):hover\s*\{\s*border-block-end-color:\s*Highlight;/,
		],
		[
			tables,
			/@media\s*\(forced-colors:\s*active\)[\s\S]*\.ran-booster-repository-record--release[\s\S]*border-inline-start:\s*4px solid Highlight;/,
		],
		[
			packages,
			/@media\s*\(forced-colors:\s*active\)[\s\S]*\.ran-booster-package-row--wordpress-active[\s\S]*border-inline-start-color:\s*Highlight;/,
		],
		[
			settings,
			/@media\s*\(forced-colors:\s*active\)[\s\S]*\.ran-booster-source-choice:has\(\s*\.ran-booster-source-choice__trigger:focus-visible\s*\)\s*\{\s*outline-color:\s*Highlight;/,
		],
		[
			releaseManagement,
			/\.ran-booster-admin\s+\.ran-booster-release-status\s*\{[^}]*padding-block:\s*var\(--ran-booster-space-(?:12|14|16)\);[^}]*border-block:\s*1px solid var\(--ran-booster-border\);/,
		],
	]);
});

test('usage disclosure meets 24px minimum target height and narrow viewports wrap activity and lookup controls', () => {
	matchPairs([
		[
			provider,
			/\.ran-booster-usage-disclosure\s*>\s*summary\s*\{[^}]*min-block-size:\s*var\(--ran-booster-space-24\);/,
		],
		[
			packages,
			/\.ran-booster-package-row__activity-summary\s*\{[^}]*white-space:\s*normal;/,
		],
		[
			provider,
			/\.ran-booster-public-lookup-profile__controls\s*\{[^}]*flex-wrap:\s*wrap;/,
		],
		[
			provider,
			/@media screen and \(max-width:\s*480px\)[\s\S]*\.ran-booster-public-lookup-profile__controls/,
		],
	]);
});

test('non-loading buttons disable color transitions so enabling solid buttons never lags mid-contrast', () => {
	assert.match(
		buttons,
		/\.ran-wp-ui-button:not\(\.is-loading\)\s*\{[^}]*transition:\s*none;/
	);
});

test('icon brand color outranks muted, subtle icon tone is retired, button icon gap uses :where(), and repo links keep flex icon gaps', () => {
	const mutedIndex = primitives.indexOf('.ran-booster-icon--muted {');
	const subtleIndex = primitives.indexOf('.ran-booster-icon--subtle');
	const brandedIndex = primitives.indexOf('.ran-booster-icon--branded {');

	assert.ok(mutedIndex >= 0, 'Missing .ran-booster-icon--muted rule');
	assert.strictEqual(
		subtleIndex,
		-1,
		'.ran-booster-icon--subtle must stay retired in favor of .ran-booster-icon--muted.'
	);
	assert.ok(brandedIndex >= 0, 'Missing .ran-booster-icon--branded rule');
	assert.ok(
		brandedIndex > mutedIndex,
		'.ran-booster-icon--branded must be declared after .ran-booster-icon--muted so verified brand colors win over fallback grey.'
	);
	assert.match(
		primitives,
		/\.ran-booster-icon--branded\s+\.ran-booster-icon__secondary\s*\{[^}]*fill:\s*var\(--ran-booster-icon-secondary-color,\s*currentColor\);/,
		'Two-tone extension icons must route secondary path fill through --ran-booster-icon-secondary-color.'
	);
	assert.match(
		primitives,
		/\.ran-booster-identity-mark--tinted\s*\{[^}]*background:\s*var\(--ran-booster-identity-mark-bg,[^;]+;[^}]*color:\s*var\(--ran-booster-identity-mark-color,/,
		'Tinted identity marks must route stock and ink colors through CSS custom properties.'
	);
	assert.match(
		primitives,
		/@media\s*\(\s*forced-colors:\s*active\s*\)[\s\S]*\.ran-booster-icon--branded\s+\.ran-booster-icon__secondary\s*\{[^}]*fill:\s*CanvasText;[\s\S]*\.ran-booster-identity-mark,\s*\.ran-booster-identity-mark--tinted\s*\{[^}]*background:\s*Canvas;[^}]*color:\s*CanvasText;/,
		'forced-colors: active must collapse two-tone secondary paths and tinted identity marks to Canvas/CanvasText.'
	);

	assert.match(
		primitives,
		/:where\(\s*:is\(\.ran-booster-admin,\s*\.ran-booster-ui-dialog-portal\)\s+:is\(\.button,\s*\.ran-wp-ui-button\):has\(>\s*\.ran-booster-icon\):not\(\[hidden\]\)\s*\)\s*\{[^}]*display:\s*inline-flex;/,
		'Icon-bearing button flex alignment must be wrapped in :where(), cover both admin and dialog portals, and exclude [hidden] so .no-js .hide-if-no-js, .no-js .button.ran-booster-copy-value__button, and [hidden] always win.'
	);
	assert.doesNotMatch(
		primitives,
		/(?<!:where\(\s*)\.ran-booster-admin\s+:is\(\.button,\s*\.ran-wp-ui-button\):has\(>\s*\.ran-booster-icon\)\s*\{/,
		'Must not declare an unwrapped high-specificity :has(> .ran-booster-icon) button rule.'
	);

	assert.match(
		packages,
		/\.ran-booster-admin\s+\.ran-booster-package-row__repo\s*\{[^}]*display:\s*flex;[^}]*gap:\s*var\(--ran-booster-space-6\);/,
		'.ran-booster-package-row__repo must use flex layout with --ran-booster-space-6 icon gap.'
	);
	assert.match(
		settings,
		/\.ran-booster-admin\s+\.ran-booster-package-summary__meta\s+>\s+\.ran-booster-repository-link\s*\{[^}]*display:\s*inline-flex;[^}]*gap:\s*var\(--ran-booster-space-6\);/,
		'.ran-booster-repository-link must use inline-flex layout with --ran-booster-space-6 icon gap.'
	);
});

test('Transporter choice cards, onboarding forced-colors, and no-JS contracts preserve borders, focus rings, and fallback visibility', () => {
	const forcedColors = (css) =>
		[
			...css.matchAll(
				/@media\s*\(\s*forced-colors:\s*active\s*\)\s*\{([\s\S]*?)\n\}/g
			),
		]
			.map((match) => match[1])
			.join('\n');
	const onboardingForced = forcedColors(onboarding);
	const portabilityForced = forcedColors(portability);
	const primitivesForced = forcedColors(primitives);

	assert.ok(
		onboardingForced.length > 0 &&
			portabilityForced.length > 0 &&
			primitivesForced.length > 0,
		'Expected @media (forced-colors: active) blocks in onboarding, portability, and primitives stylesheets.'
	);

	// Shared choice cards own Transporter's mode buttons, Update source cards, selected checkmark, and forced-colors states.
	assert.ok(
		outranks(
			specificity('.ran-booster-admin .ran-booster-choice-card'),
			specificity('a:focus')
		),
		'Scoped choice-card base selector must outrank wp-admin common.css a:focus and a:hover (0,1,1).'
	);
	matchAll(primitives, [
		/\.ran-booster-choice-cards\s*\{[^}]*grid-template-columns:\s*repeat\(3,\s*minmax\(0,\s*1fr\)\);/,
		/@media\s+screen\s+and\s+\(max-width:\s*782px\)\s*\{[\s\S]*\.ran-booster-choice-cards\s*\{\s*grid-template-columns:\s*minmax\(0,\s*1fr\);/,
		/\.ran-booster-admin\s+:is\(\.ran-booster-choice-card,\s*\.ran-booster-portability__mode\)\s*\{[^}]*--_cc-tick:\s*var\(--ran-booster-status-ok\);[^}]*padding-inline:\s*var\(--ran-booster-space-14\)\s+var\(--_cc-pad-end,\s*46px\);[^}]*border:\s*1px solid var\(--_cc-border\);[^}]*border-radius:\s*var\(--ran-booster-radius-inset\);/,
		/\.ran-booster-admin\s+:is\(\.ran-booster-choice-card,\s*\.ran-booster-portability__mode\)::after\s*\{[^}]*display:\s*var\(--_cc-check,\s*none\);[^}]*inline-size:\s*20px;[^}]*block-size:\s*20px;[^}]*border-radius:\s*var\(--ran-booster-radius-circle\);[^}]*background:\s*var\(--_cc-tick\)\s+url\("data:image\/svg\+xml,/,
		/\.ran-booster-admin\s+:is\(\s*\.ran-booster-choice-card,\s*\.ran-booster-portability__mode\s*\):focus-visible\s*\{[^}]*\boutline:/,
		/\.ran-booster-admin\s+:is\(\.ran-booster-choice-card,\s*\.ran-booster-portability__mode\):not\([\s\S]*?:disabled[\s\S]*?\[aria-disabled="true"\][\s\S]*?\.is-disabled[\s\S]*?:has\(input:disabled\)[\s\S]*?\):hover\s*\{/,
		/\.ran-booster-admin\s+:is\(\.ran-booster-choice-card,\s*\.ran-booster-portability__mode\):is\([\s\S]*?\[aria-expanded="true"\][\s\S]*?\[aria-pressed="true"\][\s\S]*?\[aria-checked="true"\][\s\S]*?\.is-active[\s\S]*?\.is-selected[\s\S]*?:checked[\s\S]*?\)\s*\{[^}]*--_cc-check:\s*block;[^}]*--_cc-fc-bw:\s*2px;[^}]*--_cc-fc-bc:\s*Highlight;/,
		/:is\(\.ran-booster-choice-card__icon,\s*\.ran-booster-portability__mode-icon\)\s*\{[^}]*inline-size:\s*38px;[^}]*block-size:\s*38px;/,
		/:is\(\.ran-booster-choice-card__icon,\s*\.ran-booster-portability__mode-icon\):where\(\s*:has\(\.ran-booster-icon--branded\)\s*\)\s*\{[^}]*background:\s*var\(--ran-booster-choice-icon-bg,\s*var\(--ran-booster-brand-ink\)\);/,
		/\.ran-booster-admin\s+:is\(\.ran-booster-choice-card,\s*\.ran-booster-portability__mode\):is\([\s\S]*?:disabled[\s\S]*?\[aria-disabled="true"\][\s\S]*?\.is-disabled[\s\S]*?:has\(input:disabled\)[\s\S]*?\)\s*\{[^}]*cursor:\s*not-allowed;/,
	]);

	// Circular green choice-card badge meets WCAG 2.2 AA contrast against both white checkmark and selected tint.
	const okHex = resolveColorToken(foundations, '--ran-booster-status-ok');
	const infoSurface = resolveColorToken(
		foundations,
		'--ran-booster-surface-info'
	);
	assert.ok(
		contrastRatio('#ffffff', okHex) >= 4.5,
		`White checkmark on --ran-booster-status-ok (${okHex}) must meet 4.5:1`
	);
	assert.ok(
		contrastRatio(okHex, infoSurface) >= 3.0,
		`Selected badge fill (${okHex}) on selected card surface (${infoSurface}) must meet 3.0:1`
	);

	const choiceForcedRule = primitivesForced.match(
		/\.ran-booster-admin\s+:is\(\.ran-booster-choice-card,\s*\.ran-booster-portability__mode\)\s*\{([^}]*)\}/
	);
	assert.ok(
		choiceForcedRule,
		'Expected forced-colors rule for shared choice cards.'
	);
	matchAll(choiceForcedRule[1], [
		/--_cc-tick:\s*Highlight;/,
		/var\(--_cc-pad-end,\s*46px\)/,
		/\bborder-width:\s*var\(--_cc-fc-bw,\s*1px\);/,
		/\bborder-color:\s*var\(--_cc-fc-bc,\s*ButtonBorder\);/,
	]);
	assert.doesNotMatch(choiceForcedRule[1], /\boutline\s*:/);
	assert.ok(
		primitives.indexOf('@media (forced-colors: active)') >
			primitives.indexOf(
				':is(.ran-booster-choice-card, .ran-booster-portability__mode)::after'
			),
		'forced-colors choice-card ::after override must follow the base ::after rule.'
	);
	matchAll(primitivesForced, [
		/\.ran-booster-admin\s+:is\(\.ran-booster-choice-card,\s*\.ran-booster-portability__mode\)::after\s*\{[^}]*content:\s*"\\2713\\FE0E"\s*\/\s*"";[^}]*background:\s*var\(--_cc-tick\);[^}]*color:\s*HighlightText;[^}]*forced-color-adjust:\s*none;/,
		/\.ran-booster-admin\s+:is\(\s*\.ran-booster-choice-card,\s*\.ran-booster-portability__mode\s*\):focus-visible\s*\{[^}]*\boutline-color:\s*Highlight;/,
		/:is\(\.ran-booster-choice-card__icon,\s*\.ran-booster-portability__mode-icon\),[\s\S]*?border-color:\s*CanvasText;[\s\S]*?background:\s*Canvas;[\s\S]*?color:\s*CanvasText;/,
		/\.ran-booster-admin\s+:is\(\.ran-booster-choice-card,\s*\.ran-booster-portability__mode\):is\([\s\S]*?:has\(input:disabled\)[\s\S]*?\)\s*\{[^}]*border-color:\s*GrayText;[^}]*color:\s*GrayText;/,
	]);

	// Retired asymmetric Transporter mode-button layout stays deleted from ran-booster-onboarding.css and ran-booster-portability.css.
	for (const css of [onboarding, portability]) {
		assert.doesNotMatch(
			css,
			/\.ran-booster-portability__mode-options--(?:native|migration)\b/,
			'Retired asymmetric Transporter mode-button layout selectors must not remain.'
		);
	}
	matchAll(onboardingForced, [
		/\.ran-booster-onboarding__welcome-skip[\s\S]*?\{[^}]*\bborder-width:\s*2px;[^}]*\bborder-color:\s*ButtonBorder;[^}]*\bbackground-color:\s*ButtonFace;[^}]*\bcolor:\s*ButtonText;/,
		/\.ran-booster-onboarding__welcome-skip[\s\S]*?:focus-visible\s*\{[^}]*\boutline-color:\s*Highlight;/,
	]);
	matchAll(portabilityForced, [
		/\.ran-booster-portability__landing\s*\{[^}]*border-color:\s*CanvasText;[^}]*background:\s*Canvas;[^}]*color:\s*CanvasText;/,
	]);
	matchAll(portability, [
		/\.ran-booster-portability__mode-group\s*\{\s*display:\s*contents;\s*\}/,
		/\.no-js\s+\.ran-booster-portability__flow:is\(\[hidden\],\s*:target\)\s*\{\s*display:\s*block;\s*\}/,
		/\.no-js\s+\.ran-booster-admin\s+\.ran-booster-portability\s+\.hide-if-no-js,\s*\.js\s+\.ran-booster-admin\s+\.ran-booster-portability\s+\.hide-if-js\s*\{\s*display:\s*none;\s*\}/,
	]);
});

test('receiver setup tabs preserve 2px inset focus ring and hide ::after when not focus-visible', () => {
	const shellCss = readCss('../../assets/ran-admin-shell.css');
	const body = (source, selector) => {
		const start = source.indexOf(`${selector} {`);
		assert.notEqual(start, -1, selector);
		return source.slice(
			start + selector.length + 2,
			source.indexOf('}', start)
		);
	};
	const declarations = (block) =>
		Object.fromEntries(
			Array.from(block.matchAll(/([\w-]+):\s*([^;]+);/g), (match) => [
				match[1],
				match[2].trim(),
			])
		);
	const resolve = (value) =>
		value.replace(/var\(--ran-booster-([\w-]+)\)/g, (_, name) =>
			extractTokenValue(foundations, `--ran-booster-${name}`)
		);

	const thin = declarations(body(shellCss, '.ran-section-navigation--thin'));
	const frame = declarations(
		body(
			provider,
			'.ran-booster-admin\n\t.ran-booster-provider-receiver__tablist\n\t> [role="tab"]::before,\n.ran-booster-admin\n\t.ran-booster-provider-receiver__tablist\n\t> [role="tab"]::after'
		)
	);
	const nonFocusAfter = declarations(
		body(
			provider,
			'.ran-booster-admin\n\t.ran-booster-provider-receiver__tablist\n\t> [role="tab"]:not(:focus-visible)::after'
		)
	);

	assert.equal(
		resolve(frame['inset-block']),
		thin['--ran-section-focus-inset']
	);
	assert.equal(resolve(frame['inset-inline']), '2px');
	assert.equal(frame['outline-width'], '2px');
	assert.equal(frame['outline-offset'], '-2px');
	assert.equal(frame['background-color'], 'transparent');
	assert.equal(frame['box-shadow'], 'none');
	assert.equal(nonFocusAfter.opacity, '0');
});

test('no Booster stylesheet uses invalid relative combinators inside :is() or :where()', () => {
	const stylesheets = boosterStylesheets();
	assert.ok(stylesheets.length > 0, 'Expected Booster CSS files');

	for (const fileUrl of stylesheets) {
		const css = fs
			.readFileSync(fileUrl, 'utf8')
			.replace(/\/\*[\s\S]*?\*\//g, '');
		assert.doesNotMatch(
			css,
			/:(?:is|where)\((?:\s*|[^()]*,\s*)[>+~]/,
			`${fileUrl.pathname} must not start a :is() or :where() branch with a relative combinator`
		);
	}

	assert.match(
		settings,
		/\[data-ran-booster-disclosure-disabled="true"\]\s*>\s*details\s*>\s*summary\[aria-disabled="true"\]/,
		'Disabled native switch-disclosure <summary> must keep its explicit child combinator outside :is().'
	);
});

test('legacy .ran-booster-validity-indicator class stays retired from 25-admin-primitives.css', () => {
	assert.doesNotMatch(
		primitives,
		/\.ran-booster-validity-indicator/,
		'Validity indicators must use the extracted .ran-wp-ui-validity-indicator styles rather than reintroducing .ran-booster-validity-indicator.'
	);
});

test('invalid-field error border and static ValidityIndicator spacing cover Transporter, manual setup, and switch-to-branch', () => {
	const requiredContainers = [
		'.ran-booster-settings-field',
		'.ran-booster-release-return__branch-field',
		'.ran-booster-portability__flow .ran-booster-portability__export-form',
		'.ran-booster-portability__flow .ran-booster-portability__upload .ran-booster-portability__import-field',
		'.ran-booster-credential-modal__form',
		'.ran-booster-manual-setup__secret-form',
	];

	const rules = {
		rest: /([^{]+)\{\s*border-color:\s*var\(--wpds-color-stroke-interactive-error\);\s*\}/,
		hover: /([^{]+)\{\s*border-color:\s*var\(--wpds-color-stroke-interactive-error-active\);\s*\}/,
		focus: /([^{]+)\{\s*border-color:\s*var\(--wpds-color-stroke-interactive-error\);\s*box-shadow:\s*0 0 0 1px var\(--wpds-color-stroke-interactive-error\);\s*\}/,
	};

	for (const [state, pattern] of Object.entries(rules)) {
		const match = primitives.match(pattern);
		assert.ok(
			match,
			`Expected invalid-field error border rule for state: ${state}`
		);
		const selector = match[1].trim().replace(/\s+/g, ' ');
		const statePseudo = state === 'rest' ? '' : `:${state}`;
		assert.strictEqual(
			selector.includes(':hover'),
			state === 'hover',
			`Invalid-field ${state} border rule must ${state === 'hover' ? 'include' : 'exclude'} :hover`
		);
		assert.strictEqual(
			selector.includes(':focus'),
			state === 'focus',
			`Invalid-field ${state} border rule must ${state === 'focus' ? 'include' : 'exclude'} :focus`
		);
		for (const required of [
			`:is(input, select, textarea)[aria-invalid="true"]${statePseudo}`,
			':is(.ran-booster-admin, .ran-booster-ui-dialog-portal)',
			...requiredContainers,
		]) {
			assert.ok(
				selector.includes(required),
				`Invalid-field ${state} border rule must include ${required}`
			);
		}
	}

	const spacingMatch = primitives.match(
		/([^{]+)\{\s*margin-block:\s*var\(--wpds-dimension-gap-sm\) 0;\s*\}/
	);
	assert.ok(spacingMatch, 'Expected static ValidityIndicator spacing rule.');
	const spacingSelector = spacingMatch[1].trim().replace(/\s+/g, ' ');
	for (const required of [
		'p.ran-wp-ui-validity-indicator',
		'.ran-booster-manual-setup__secret-form',
		'.ran-booster-portability__import-field',
	]) {
		assert.ok(
			spacingSelector.includes(required),
			`ValidityIndicator spacing rule must cover ${required}`
		);
	}
});

test('PageHeader CSS enforces responsive 48px-to-40px tiles, flush provider notices, and retired header cleanup', () => {
	matchPairs([
		[
			primitives,
			/\.ran-booster-identity-mark\s*\{[^}]*inline-size:\s*48px;[^}]*block-size:\s*48px;/,
		],
		[
			primitives,
			/@media screen and \(max-width:\s*600px\)[\s\S]*\.ran-booster-identity-mark\s*\{[^}]*inline-size:\s*40px;[^}]*block-size:\s*40px;/,
		],
		[
			provider,
			/\.ran-booster-provider__notice\s*\{[^}]*margin-inline:\s*0;/,
		],
	]);
	assert.doesNotMatch(
		`${provider}\n${packages}\n${settings}`,
		/\.ran-booster-(?:provider-management__header|package-heading-row|package-settings__heading)\b/
	);
});

test('AdminDisclosure CSS and cards.js enforce compact heading parity, no-JS disabled blocking, heading.id hoisting, and retired aliases', () => {
	const cardsJs = fs.readFileSync(
		new URL('../../assets/ran-booster-cards.js', import.meta.url),
		'utf8'
	);
	matchPairs([
		[
			primitives,
			/\[data-ran-booster-ui-disclosure-density="compact"\]\s+\.ran-booster-ui-disclosure__header\s+\.ran-booster-section__title\s*\{[^}]*font-size:\s*inherit;[^}]*font-weight:\s*inherit;[^}]*line-height:\s*inherit;/,
		],
		[
			settings,
			/\.ran-booster-switch-disclosure__disabled-trigger\s*\{[^}]*padding-block:\s*var\(--ran-booster-space-8\);[^}]*font-weight:\s*var\(--ran-booster-font-weight-medium\);[^}]*line-height:\s*20px;/,
		],
		[
			settings,
			/\.ran-booster-switch-disclosure__disabled-trigger\s+\.ran-booster-section__title\s*\{[^}]*font-size:\s*inherit;[^}]*font-weight:\s*inherit;[^}]*line-height:\s*inherit;/,
		],
		[
			settings,
			/\[data-ran-booster-disclosure-disabled="true"\]\s*>\s*details\s*>\s*summary\[aria-disabled="true"\]\s*\{[^}]*pointer-events:\s*none;/,
		],
		[
			releaseManagement,
			/\.ran-booster-switch-confirmation__changes\s+:is\(h3,\s*h5\)/,
		],
		[
			cardsJs,
			/headerProps\.id\s*=\s*headingId;\s*heading\.removeAttribute\('id'\);/,
		],
		[cardsJs, /entry\.heading\.id\s*=\s*entry\.headingId;/],
	]);
	assert.doesNotMatch(
		primitives,
		/package-advanced-settings|\.ran-booster-troubleshooting__entry-/
	);
	assert.doesNotMatch(cardsJs, /installation-component/);
});

test('SwitchRow, ReadinessList, table focus-visible, and colocated confirm-action CSS contracts hold', () => {
	const cardsJs = fs.readFileSync(
		new URL('../../assets/ran-booster-cards.js', import.meta.url),
		'utf8'
	);
	matchPairs([
		[
			tables,
			/\.ran-booster-admin\s+\.ran-booster-data-table-wrap:focus-visible\s*\{[^}]*outline:\s*2px solid var\(--ran-booster-focus-color\);[^}]*outline-offset:\s*-2px;/,
		],
		[
			tables,
			/@media\s*\(forced-colors:\s*active\)\s*\{[^@]*\.ran-booster-admin\s+\.ran-booster-data-table-wrap:focus-visible\s*\{[^}]*outline:\s*2px solid Highlight;/,
		],
		[
			settings,
			/\.ran-booster-admin\s+\.ran-booster-readiness-item__message\s*\{[^}]*color:\s*var\(--ran-booster-text-muted\);/,
		],
		[
			settings,
			/@media\s+screen\s+and\s+\(max-width:\s*782px\)\s*\{[\s\S]*?\.ran-booster-admin\s+\.ran-booster-settings__switch-row\s+\[data-ran-booster-badge\]\s*\{[^}]*min-block-size:\s*var\(--ran-booster-space-24\);[^}]*--wpds-dimension-padding-xs:\s*var\(--ran-booster-space-4\);/,
		],
		[
			primitives,
			/\.ran-booster-admin\s+\.ran-booster-confirm-action__form\b/,
		],
		[
			primitives,
			/\.ran-booster-admin\s+\.ran-booster-confirm-action__actions\b/,
		],
		[cardsJs, /fallback\?\.tagName !== 'SPAN'/],
	]);
	assert.doesNotMatch(
		settings,
		/\.ran-booster-readiness-item\s*>\s*span:last-child/
	);
	assert.doesNotMatch(provider, /\.ran-booster-webhook-url\b/);
	assert.doesNotMatch(
		`${provider}\n${settings}`,
		/\.ran-booster-confirm-action__/
	);
	assert.doesNotMatch(onboarding, /\.ran-booster-data-table-wrap/);
	assert.doesNotMatch(cardsJs, /fallback\?\.tagName !== 'LABEL'/);
});

test('checked Switch WPDS blue and flat Active/Inactive status pills meet WCAG 2.2 AA contrast contracts', () => {
	const wpdsTokens = readCss('../../assets/lib/ran-booster-wpds-tokens.css');
	const wpUiStatic = readCss('../../assets/lib/ran-booster-wp-ui-static.css');
	const settingsJs = readCss('../../assets/ran-booster-settings.js');

	const checkedSwitchBg = resolveColorToken(
		foundations,
		'--ran-booster-switch-checked-bg'
	);
	assert.equal(checkedSwitchBg, '#3858e9');
	for (const [bg, minRatio, label] of [
		['#ffffff', 3.0, 'white surface'],
		['#f0f0f1', 3.0, 'neutral-100 surface'],
	]) {
		assert.ok(
			contrastRatio(checkedSwitchBg, bg) >= minRatio,
			`Checked Switch fill (${checkedSwitchBg}) must meet ${minRatio.toFixed(1)}:1 on ${label}`
		);
	}
	assert.ok(
		contrastRatio('#ffffff', checkedSwitchBg) >= 3.0,
		'Checked Switch thumb (#ffffff) must meet 3.0:1 against WPDS blue track'
	);

	// Verify native @wordpress/ui Badge stable (Active) and draft (Inactive) contrast >= 4.5:1.
	const wpdsColors = Object.fromEntries(
		[...wpdsTokens.matchAll(/--wpds-color-([a-z-]+):\s*([^;]+);/g)].map(
			([, name, value]) => [name, value.trim()]
		)
	);
	const stableBg = wpdsColors['background-surface-success'];
	const stableFg = wpdsColors['foreground-content-success'];
	const draftBg = wpdsColors['background-surface-neutral-weak'];
	const draftFg = wpdsColors['foreground-content-neutral'];
	assert.ok(
		contrastRatio(stableFg, stableBg) >= 4.5,
		`is-stable-intent (${stableFg} on ${stableBg}) must meet 4.5:1`
	);
	assert.ok(
		contrastRatio(draftFg, draftBg) >= 4.5,
		`is-draft-intent (${draftFg} on ${draftBg}) must meet 4.5:1`
	);
	assert.match(wpUiStatic, /\.ran-wp-ui-badge\.is-draft-intent\{/);
	assert.doesNotMatch(
		wpUiStatic,
		/\.ran-wp-ui-badge\.is-draft-intent\{[^}]*border:/,
		'is-draft-intent must remain borderless'
	);

	assert.doesNotMatch(
		settings,
		/\[data-ran-booster-badge\]\.is-stable-intent/,
		'65-package-settings.css must not repaint active toggle pills with --wp-admin-theme-color'
	);
	assert.match(
		settingsJs,
		/active\s*\?\s*__\('Active',\s*'ran-booster'\)\s*:\s*__\('Inactive',\s*'ran-booster'\)/
	);
	assert.match(settingsJs, /active\s*\?\s*'stable'\s*:\s*'draft'/);
});

test('switch confirmation amber/danger tones meet WCAG 2.2 AA contrast, forced-colors, and dialog tone contracts', () => {
	const dialogJs = readCss('../../assets/ran-booster-dialog.js');
	const releaseJs = readCss('../../assets/ran-booster-release-management.js');
	const dangerText = resolveColorToken(
		foundations,
		'--ran-booster-text-danger'
	);
	const dangerBorder = resolveColorToken(
		foundations,
		'--ran-booster-status-error-border'
	);
	const errorSurface = '#fff6f5';
	const amberInk = '#8a5a00';
	const amberSurface = '#fdf7e9';

	assert.ok(
		contrastRatio(dangerText, '#ffffff') >= 4.5,
		`Danger label/icon (${dangerText}) must meet 4.5:1 against white`
	);
	assert.ok(
		contrastRatio(dangerText, errorSurface) >= 4.5,
		`Danger text (${dangerText}) must meet 4.5:1 on error tint (${errorSurface})`
	);
	assert.ok(
		contrastRatio(dangerBorder, '#ffffff') >= 3.0 &&
			contrastRatio(dangerBorder, errorSurface) >= 3.0,
		`Danger border (${dangerBorder}) must meet 3.0:1 UI contrast`
	);
	assert.ok(
		contrastRatio(amberInk, '#ffffff') >= 4.5 &&
			contrastRatio(amberInk, amberSurface) >= 4.5,
		`Amber caution (${amberInk}) must meet 4.5:1 on white and amber tint`
	);

	matchPairs([
		[
			releaseManagement,
			/\.ran-booster-transition-dialog__header\.is-tone-danger\s*\{[^}]*background-color:\s*var\(--wpds-color-background-surface-error-weak\);[^}]*border-block-end-color:\s*var\(--ran-booster-status-error-border\);/,
		],
		[
			releaseManagement,
			/\.ran-booster-transition-card\.is-tone-danger\s+\.ran-booster-transition-card__side--after\s*\{[^}]*border-color:\s*var\(--ran-booster-status-error-border\);/,
		],
		[
			releaseManagement,
			/\.ran-booster-transition-card\.is-tone-danger\s+\.ran-booster-transition-card__icon--target\s*\{[^}]*background-color:\s*var\(--ran-booster-text-danger\);/,
		],
		[
			releaseManagement,
			/\.ran-booster-transition-card\.is-tone-danger\s+\.ran-booster-transition-card__side--after\s+\.ran-booster-transition-card__label\s*\{[^}]*color:\s*var\(--ran-booster-text-danger\);/,
		],
		[
			releaseManagement,
			/\.ran-booster-transition-card\.is-tone-danger\s+\.ran-booster-transition-card__choice:has\(input:checked\)\s*\{[^}]*border-color:\s*var\(--ran-booster-status-error-border\);/,
		],
		[
			releaseManagement,
			/\.ran-booster-transition-card:is\(\s*\.is-tone-mist,\s*\.is-tone-amber,\s*\.is-tone-danger\s*\)\s+\.ran-booster-transition-card__choice:has\(input:checked\)/,
		],
		[
			releaseManagement,
			/\.ran-booster-admin\s+\.ran-wp-ui-button\.ran-booster-button--caution\.is-solid:not\(/,
		],
		[dialogJs, /value === 'amber'\s*\|\|\s*value === 'danger'/],
		[releaseJs, /'ran-booster-button--danger',\s*tone === 'danger'/],
		[releaseJs, /'is-tone-amber',\s*'is-tone-danger'/],
	]);
});

test('CSS cascade hygiene enforces zero self-inflicted !important, zero Booster-owned IDs, and layout tokens (#2843)', () => {
	const allowedCoreIds = new Set([
		'#wpadminbar',
		'#adminmenumain',
		'#wpfooter',
		'#screen-meta',
		'#screen-meta-links',
		'#wpcontent',
		'#wpbody',
		'#wpbody-content',
		'#wpwrap',
		'#update-nag',
		'#adminmenu',
		'#toplevel_page_ran-booster',
		'#the-list',
	]);
	const importantFiles = new Map();
	const boosterIds = [];

	for (const fileUrl of boosterStylesheets()) {
		const name = fileUrl.pathname.split('/').pop();
		const bare = fs
			.readFileSync(fileUrl, 'utf8')
			.replace(/\/\*[\s\S]*?\*\//g, '');
		const importantCount = (bare.match(/!important/g) || []).length;
		if (importantCount > 0) {
			importantFiles.set(name, importantCount);
		}
		for (const [, selector] of bare.matchAll(/([^{}@;]+)\{/g)) {
			for (const [id] of selector.matchAll(/#[a-zA-Z_-][\w-]*/g)) {
				if (!allowedCoreIds.has(id)) {
					boosterIds.push(`${name}: ${id}`);
				}
			}
		}
	}

	assert.deepEqual(
		Object.fromEntries(importantFiles),
		{
			'ran-booster-documentation.css': 4,
		},
		'Only @media print rules may use !important.'
	);
	assert.deepEqual(
		boosterIds,
		[],
		'Booster-owned stylesheets must not use Booster-owned CSS ID selectors.'
	);

	const activity = readCss(
		'../../assets/ran-booster/50-troubleshooting-and-activity.css'
	);
	const webhook = readCss(
		'../../assets/ran-booster-repository-webhook-management.css'
	);

	matchPairs([
		[
			primitives,
			/--ran-booster-card-pad-block-start:\s*0;[\s\S]*--ran-booster-card-pad-block-end:\s*0;[\s\S]*--ran-booster-card-pad-inline:\s*0;[\s\S]*--ran-booster-footer-justify:\s*flex-start;[\s\S]*--ran-booster-footer-margin-block-start:\s*0;/,
		],
		[
			primitives,
			/@layer\s+ran-booster-base\s*\{[\s\S]*:is\(\.ran-booster-admin,\s*\.ran-booster-ui-dialog-portal\)/,
		],
		[
			primitives,
			/\.ran-booster-card__content,[\s\S]*>\s*:nth-last-child\(\s*1\s+of\s+:where\(/,
		],
		[
			settings,
			/\.ran-booster-settings-section__body--footed:where\(\s*:has\(\[data-ran-booster-branch-install-actions\]\[hidden\]\)\s*\)/,
		],
		[
			releaseManagement,
			/\.ran-booster-confirm-dialog\s+\.ran-booster-button--caution:not\(:disabled,\s*\[aria-disabled="true"\]\)/,
		],
		[
			activity,
			/\.ran-booster-admin\s+\.ran-booster-activity\s+select\[name="activity_package"\]/,
		],
		[
			portability,
			/\.ran-booster-admin\s+\.ran-booster-portability__review-progress\s*\{/,
		],
		[
			webhook,
			/\.ran-booster-admin\s+\.ran-booster-repository-webhook-management__error:empty\s*\{\s*display:\s*none;\s*\}/,
		],
	]);

	assert.doesNotMatch(
		primitives,
		/\.ran-booster-card__content\s+:nth-last-child\(/,
		'Card trailing-block reset must stay scoped to direct children.'
	);
	assert.doesNotMatch(
		settings,
		/:not\(\s*:has\(>\s*\[data-ran-booster-branch-install-actions\]\[hidden\]\)/,
		'Footer visibility coupling must not use (0,6,0) :not(:has(> ...)).'
	);
	assert.doesNotMatch(
		releaseManagement,
		/\.ran-booster-confirm-dialog\.is-warning\s*>\s*div:last-child\s+button:last-of-type/,
		'Warning AlertDialog caution CTA must use explicit class hook, not positional DOM selectors.'
	);
});

test('delete credential modal hierarchy, Dialog-portal Popover stacking, chip target size, and forced-colors contracts hold', () => {
	const deleteBlock = provider.slice(
		provider.indexOf('.ran-booster-delete-credential-lead')
	);
	matchPairs([
		[
			primitives,
			/\.ran-booster-ui-dialog-portal\s*\{[^}]*--wp-ui-popover-z-index:\s*calc\(var\(--ran-booster-layer-modal\)\s*\+\s*1\);/,
		],
		[
			primitives,
			/\.ran-booster-popover-anchor\[hidden\]\s*\{\s*display:\s*none;\s*\}/,
		],
		[
			deleteBlock,
			/\.ran-booster-delete-credential-impact,\s*\.ran-booster-credential-modal__form\s*>\s*\.ran-booster-delete-credential-packages\s*\{[^}]*border:\s*1px solid var\(--ran-booster-border\);[^}]*background:\s*var\(--ran-booster-surface-subtle\);/,
		],
		[
			deleteBlock,
			/\.ran-booster-delete-credential-package-link\s*\{[^}]*min-block-size:\s*var\(--ran-booster-space-24\);[^}]*text-decoration:\s*underline;[\s\S]*&:is\(a\):focus-visible\s*\{[^}]*box-shadow:\s*none;/,
		],
		[
			deleteBlock,
			/\.ran-booster-delete-credential-package-link--unavailable\s*\{[^}]*\}[\s\S]*@media\s*\(forced-colors:\s*active\)[\s\S]*\.ran-booster-delete-credential-impact,[\s\S]*\.ran-booster-credential-modal__form\s*>\s*\.ran-booster-delete-credential-packages\s*\{[^}]*border-color:\s*CanvasText;[^}]*background:\s*Canvas;[\s\S]*\.ran-booster-delete-credential-package-link\s*\{[^}]*border-color:\s*LinkText;[^}]*color:\s*LinkText;[\s\S]*\.ran-booster-delete-credential-package-link--unavailable\s*\{[^}]*border-color:\s*GrayText;[^}]*color:\s*GrayText;/,
		],
	]);
	assert.doesNotMatch(
		deleteBlock,
		/\b(?:margin|padding|border)-(?:left|right|top|bottom)\b/,
		'Delete credential modal CSS must use logical properties for RTL parity.'
	);
});

test('onboarding and overview presentation toggle buttons share coordinate tokens, logical offsets, min-inline-size, and mobile reset', () => {
	assert.equal(
		extractTokenValue(
			onboarding,
			'--ran-booster-onboarding-toggle-inset-block'
		),
		'13px'
	);
	assert.equal(
		extractTokenValue(
			onboarding,
			'--ran-booster-onboarding-toggle-inset-inline'
		),
		'13px'
	);

	matchAll(onboarding, [
		/\.ran-booster-admin\s+\.ran-booster-onboarding\s*\{[^}]*--ran-booster-onboarding-toggle-inset-block:\s*13px;[^}]*--ran-booster-onboarding-toggle-inset-inline:\s*13px;/,
		/\.ran-booster-admin\s+\.ran-booster-onboarding__header\s*>\s*\.ran-booster-identity-header__actions\s*\{[^}]*align-self:\s*start;[^}]*padding-block-start:\s*var\(--ran-booster-onboarding-toggle-inset-block\);[^}]*padding-inline-end:\s*var\(--ran-booster-onboarding-toggle-inset-inline\);/,
		/\.ran-booster-admin\s+\[data-ran-booster-ui-button="overview-presentation"\]\s+:is\(\s*\[data-ran-booster-ui-button-fallback\],\s*\[data-ran-booster-ui-button-mount\]\s+button\s*\)\s*\{[^}]*min-inline-size:\s*192px;[^}]*justify-content:\s*center;[^}]*text-align:\s*center;/,
		/\.ran-booster-admin\s+\.ran-booster-onboarding__welcome-skip\s*\{[^}]*float:\s*inline-end;[^}]*margin-block:\s*calc\(\s*var\(--ran-booster-onboarding-toggle-inset-block\)\s*-\s*var\(--ran-booster-space-24\)\s*-\s*1px\s*\)\s+var\(--ran-booster-space-12\);[^}]*margin-inline:\s*var\(--ran-booster-space-16\)\s+calc\(\s*var\(--ran-booster-onboarding-toggle-inset-inline\)\s*-\s*var\(--ran-booster-space-24\)\s*-\s*1px\s*\);/,
		/@media\s+screen\s+and\s+\(max-width:\s*600px\)\s*\{[^}]*\.ran-booster-admin\s+\.ran-booster-onboarding__header\s*>\s*\.ran-booster-identity-header__actions\s*\{\s*padding:\s*0;\s*\}/,
		/@media\s+screen\s+and\s+\(max-width:\s*480px\)\s*\{[\s\S]*?\.ran-booster-admin\s+\.ran-booster-onboarding__welcome-skip\s*\{\s*margin-inline-end:\s*calc\(\s*var\(--ran-booster-onboarding-toggle-inset-inline\)\s*-\s*var\(--ran-booster-space-16\)\s*-\s*1px\s*\);\s*\}/,
	]);

	// Consolidated button sizing rule must not be duplicated under header/welcome-skip or use fixed inline-size.
	assert.doesNotMatch(
		onboarding,
		/\.ran-booster-onboarding__(?:header|welcome-skip)\s+\[data-ran-booster-ui-button="overview-presentation"\][^{]*\{[^}]*(?:min-)?inline-size:/,
		'Presentation toggle sizing must stay consolidated in the shared [data-ran-booster-ui-button="overview-presentation"] rule.'
	);
	assert.doesNotMatch(
		onboarding,
		/\[data-ran-booster-ui-button="overview-presentation"\][^{]*\{[^}]*(?<![\w-])(?:inline-size|width):/,
		'Presentation toggle buttons must use min-inline-size (never fixed inline-size/width) so longer translations expand cleanly.'
	);
});

test('toned warning and danger disclosures unify 2px/1.5px borders, global semantic icons, and cascade-ordered forced-colors overrides', () => {
	const warningBorderRule =
		'.ran-booster-admin [data-ran-booster-ui-disclosure-tone="warning"] {';
	const dangerBorderRule =
		'.ran-booster-admin [data-ran-booster-ui-disclosure-tone="danger"] {';
	const warningIconRule = '.ran-booster-icon--warning {';
	const dangerIconRule = '.ran-booster-icon--danger {';
	const hidpiBlock =
		'@media (-webkit-min-device-pixel-ratio: 2), (min-resolution: 192dpi)';
	const forcedColorsIndex = primitives.lastIndexOf(
		'@media (forced-colors: active)'
	);

	assert.ok(forcedColorsIndex >= 0, 'Missing forced-colors block');
	for (const needle of [
		warningBorderRule,
		dangerBorderRule,
		warningIconRule,
		dangerIconRule,
	]) {
		const idx = primitives.indexOf(needle);
		assert.ok(idx >= 0, `Missing base rule: ${needle}`);
		assert.ok(
			forcedColorsIndex > idx,
			`@media (forced-colors: active) must appear after ${needle}`
		);
	}
	assert.ok(
		primitives.indexOf(hidpiBlock) > primitives.indexOf(dangerBorderRule),
		'HiDPI border-width media query must appear after toned disclosure base rules.'
	);

	assert.ok(
		outranks(
			specificity(
				'.ran-booster-admin [data-ran-booster-ui-disclosure]:is([data-ran-booster-ui-disclosure-tone="warning"], [data-ran-booster-ui-disclosure-tone="danger"]):not([data-ran-booster-ui-disclosure="documentation"]) > details[data-ran-booster-ui-disclosure-fallback]'
			),
			specificity(
				'.ran-booster-admin [data-ran-booster-ui-disclosure]:not([data-ran-booster-ui-disclosure="documentation"]) > details[data-ran-booster-ui-disclosure-fallback]'
			)
		),
		'Toned fallback disclosure selector must outrank the neutral fallback frame selector.'
	);

	const forcedColorsSlice = primitives.slice(forcedColorsIndex);
	matchPairs([
		[
			primitives,
			/\.ran-booster-admin\s+\[data-ran-booster-ui-disclosure-tone="warning"\]\s*\{\s*--_disclosure-tone-border:\s*var\(--ran-booster-status-warning-border\);\s*\}/,
		],
		[
			primitives,
			/\.ran-booster-admin\s+\[data-ran-booster-ui-disclosure-tone="danger"\]\s*\{\s*--_disclosure-tone-border:\s*var\(--ran-booster-status-error-border\);\s*\}/,
		],
		[
			primitives,
			/\.ran-booster-admin\s+:is\(\s*\[data-ran-booster-ui-disclosure-tone="warning"\],\s*\[data-ran-booster-ui-disclosure-tone="danger"\]\s*\)\s*>\s*\*\s*>\s*\.ran-booster-ui-disclosure,\s*\.ran-booster-admin\s+\[data-ran-booster-ui-disclosure\]:is\(\s*\[data-ran-booster-ui-disclosure-tone="warning"\],\s*\[data-ran-booster-ui-disclosure-tone="danger"\]\s*\):not\(\[data-ran-booster-ui-disclosure="documentation"\]\)\s*>\s*details\[data-ran-booster-ui-disclosure-fallback\]\s*\{\s*border-width:\s*var\(--_disclosure-tone-width,\s*var\(--wpds-border-width-sm\)\);\s*border-color:\s*var\(--_disclosure-tone-border\);\s*\}/,
		],
		[
			primitives,
			/@media\s*\(-webkit-min-device-pixel-ratio:\s*2\),\s*\(min-resolution:\s*192dpi\)\s*\{\s*\.ran-booster-admin\s+:is\(\s*\[data-ran-booster-ui-disclosure-tone="warning"\],\s*\[data-ran-booster-ui-disclosure-tone="danger"\]\s*\)\s*\{\s*--_disclosure-tone-width:\s*1\.5px;\s*\}\s*\}/,
		],
		[
			primitives,
			/\.ran-booster-icon--warning\s*\{\s*color:\s*var\(--ran-booster-status-warning\);\s*\}/,
		],
		[
			primitives,
			/\.ran-booster-icon--danger\s*\{\s*color:\s*var\(--ran-booster-text-danger\);\s*\}/,
		],
		[
			forcedColorsSlice,
			/\.ran-booster-admin\s+:is\(\s*\[data-ran-booster-ui-disclosure-tone="warning"\],\s*\[data-ran-booster-ui-disclosure-tone="danger"\]\s*\)\s*\{\s*--_disclosure-tone-border:\s*CanvasText;\s*\}/,
		],
		[
			forcedColorsSlice,
			/\.ran-booster-icon--branded,\s*\.ran-booster-icon--danger,\s*\.ran-booster-icon--muted,\s*\.ran-booster-icon--warning\s*\{\s*color:\s*CanvasText;\s*\}/,
		],
	]);

	assert.doesNotMatch(
		onboarding,
		/\.ran-booster-overview-attention--warning\b/,
		'Bespoke .ran-booster-overview-attention--warning border override must stay retired.'
	);
	assert.doesNotMatch(
		settings,
		/\.ran-booster-package-danger-zone\s+(?:\.ran-booster-ui-disclosure|>\s*details\[data-ran-booster-ui-disclosure-fallback\]|\.ran-booster-icon--danger)\b/,
		'Bespoke .ran-booster-package-danger-zone border/icon overrides must stay retired.'
	);
});

test('Credentials Validate button reserves busy-label width via ::after without colliding with ::before stripes and balances wrapped actions (#2896)', () => {
	assert.match(
		buttons,
		/\.ran-booster-update-is-active::before\s*\{/,
		'Animated progress stripes must remain on ::before so ::after stays free for the busy-label sizer.'
	);
	assert.doesNotMatch(
		provider,
		/\[data-ran-booster-credential-validation\]\s+button\[type="submit"\]\[data-ran-booster-busy-label\][^:]*::before/,
		'Credentials Validate sizer must not use ::before (reserved for .ran-booster-update-is-active).'
	);

	const actionsSlice = provider.slice(
		provider.indexOf('[data-ran-booster-credential-validation]'),
		provider.indexOf('.ran-booster-usage-list__locator')
	);
	assert.ok(
		actionsSlice.length > 0,
		'Expected Credentials action rules in 30-provider-cards.css.'
	);
	matchAll(actionsSlice, [
		/\[data-ran-booster-credential-validation\]\s+button\[type="submit"\]\[data-ran-booster-busy-label\]:not\(\[hidden\]\)\s*\{[^}]*display:\s*inline-grid;[^}]*place-content:\s*center;[^}]*justify-items:\s*center;[^}]*row-gap:\s*0;/,
		/\[data-ran-booster-credential-validation\]\s+button\[type="submit"\]\[data-ran-booster-busy-label\]::after\s*\{[^}]*content:\s*attr\(data-ran-booster-busy-label\);[^}]*block-size:\s*0;[^}]*overflow:\s*hidden;[^}]*visibility:\s*hidden;[^}]*white-space:\s*nowrap;[^}]*pointer-events:\s*none;[^}]*user-select:\s*none;/,
		/:where\(\.ran-booster-provider-management-table--access\)\s+\.ran-booster-provider-management-table__actions\s+>\s+\.ran-booster-actions\s*\{[\s\S]*?inline-size:\s*fit-content;[\s\S]*?max-inline-size:\s*100%;[\s\S]*?&\s*>\s*:is\(\.ran-booster-inline-form,\s*\.button,\s*\.ran-wp-ui-button\)\s*\{\s*flex:\s*1 1 auto;\s*\}[\s\S]*?&\s*>\s*\.ran-booster-inline-form\s*\{\s*display:\s*flex;[\s\S]*?&\s*>\s*:is\(\.button,\s*\.ran-wp-ui-button\)\s*\{\s*inline-size:\s*100%;\s*\}[\s\S]*?&\s*>\s*\.ran-booster-inline-form:has\(\+\s*\.description\)\s*\{\s*flex-grow:\s*0;\s*\}[\s\S]*?&\s*>\s*\.description\s*\{\s*flex:\s*1 0 100%;\s*\}/,
		/@media\s+screen\s+and\s+\(min-width:\s*783px\)\s*\{[\s\S]*:where\(\.ran-booster-provider-management-table--access\)\s+\.ran-booster-provider-management-table__actions\s+>\s+\.ran-booster-actions\s*\{\s*margin-inline-start:\s*auto;\s*&\s*>\s*\.description\s*\{\s*text-align:\s*end;\s*\}\s*\}/,
		/@media\s+screen\s+and\s+\(min-width:\s*1101px\)\s*\{[\s\S]*\.ran-booster-provider-management-table--access\s+\.ran-booster-provider-management-table__actions\s*\{[^}]*inline-size:\s*19rem;[^}]*min-inline-size:\s*19rem;/,
	]);
	assert.doesNotMatch(
		actionsSlice,
		/\b(?:margin|padding|border)-(?:left|right|top|bottom)\b/,
		'Credentials action layout rules must use logical properties for RTL parity.'
	);
});

test('disabled source-choice cards maintain >= 4.5:1 copy contrast without opacity dimming and preserve forced-colors GrayText parity', () => {
	const subtleSurface = resolveColorToken(
		foundations,
		'--ran-booster-surface-subtle'
	);
	const mutedText = resolveColorToken(
		foundations,
		'--ran-booster-text-muted'
	);
	const subtleText = resolveColorToken(
		foundations,
		'--ran-booster-text-subtle'
	);

	assert.ok(
		contrastRatio(mutedText, subtleSurface) >= 4.5,
		`Disabled source-choice heading (${mutedText}) must meet 4.5:1 on subtle surface (${subtleSurface})`
	);
	assert.ok(
		contrastRatio(subtleText, subtleSurface) >= 4.5,
		`Disabled source-choice description/meta (${subtleText}) must meet 4.5:1 on subtle surface (${subtleSurface})`
	);

	matchAll(settings, [
		/\.ran-booster-admin\s+\.ran-booster-package-source-shell:is\(:disabled,\s*\.is-disabled\)\s+\.ran-booster-source-choice,[\s\S]*?\.ran-booster-source-choice:is\(\s*\.is-disabled,\s*:has\(\.ran-booster-source-choice__input:disabled\),\s*:has\(\.ran-booster-source-choice__input\[aria-disabled="true"\]\)\s*\)\s*\{[^}]*--_cc-border:\s*var\(--ran-booster-control-border\);[^}]*--_cc-bg:\s*var\(--ran-booster-surface-subtle\);[^}]*--_sc-heading:\s*var\(--ran-booster-text-muted\);[^}]*--_sc-copy:\s*var\(--ran-booster-text-subtle\);[^}]*color:\s*var\(--ran-booster-text-subtle\);[^}]*cursor:\s*not-allowed;/,
		/\.ran-booster-source-choice\s+strong\s*\{[^}]*color:\s*var\(--_sc-heading,\s*var\(--ran-booster-text\)\);/,
		/\.ran-booster-source-choice\s+small\s*\{[^}]*color:\s*var\(--_sc-copy,\s*var\(--ran-booster-text\)\);/,
		/\.ran-booster-source-choice__meta\s*\{[^}]*color:\s*var\(--_sc-meta,\s*var\(--ran-booster-text-subtle\)\);/,
		/@media\s*\(forced-colors:\s*active\)[\s\S]*\.ran-booster-package-source-shell:is\(:disabled,\s*\.is-disabled\)\s+\.ran-booster-source-choice,\s*\.ran-booster-admin\s+\.ran-booster-package-source-shell:is\(:disabled,\s*\.is-disabled\)\s+\.ran-booster-source-choice:is\(:hover,\s*:focus,\s*:focus-within\),[\s\S]*?--_sc-heading:\s*GrayText;[\s\S]*?--_sc-copy:\s*GrayText;[\s\S]*?--_sc-meta:\s*GrayText;[\s\S]*?border-color:\s*GrayText;[\s\S]*?color:\s*GrayText;/,
	]);
});
