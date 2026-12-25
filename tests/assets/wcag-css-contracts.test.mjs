import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

const readCss = (relativePath) =>
	fs.readFileSync(new URL(relativePath, import.meta.url), 'utf8');

const foundations = readCss('../../assets/ran-booster/00-foundations.css');
const buttons = readCss('../../assets/ran-booster/10-buttons.css');
const primitives = readCss('../../assets/ran-booster/25-admin-primitives.css');
const provider = readCss('../../assets/ran-booster/30-provider-cards.css');
const tables = readCss('../../assets/ran-booster/40-tables-and-pills.css');
const packages = readCss('../../assets/ran-booster/60-packages.css');
const settings = readCss('../../assets/ran-booster/65-package-settings.css');
const responsive = readCss('../../assets/ran-booster/80-responsive.css');
const onboarding = readCss('../../assets/ran-booster-onboarding.css');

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
	const okHex = resolveColorToken(foundations, '--ran-booster-status-ok');
	const warningHex = resolveColorToken(
		foundations,
		'--ran-booster-status-warning'
	);
	const borderHex = resolveColorToken(
		foundations,
		'--ran-booster-control-border'
	);

	assert.ok(
		contrastRatio(okHex, '#ffffff') >= 4.5,
		`--ran-booster-status-ok (${okHex}) must meet 4.5:1 on #ffffff`
	);
	assert.ok(
		contrastRatio(okHex, '#f0f0f1') >= 4.5,
		`--ran-booster-status-ok (${okHex}) must meet 4.5:1 on #f0f0f1`
	);
	assert.ok(
		contrastRatio(warningHex, '#ffffff') >= 4.5,
		`--ran-booster-status-warning (${warningHex}) must meet 4.5:1 on #ffffff`
	);
	assert.ok(
		contrastRatio(warningHex, '#f0f0f1') >= 4.5,
		`--ran-booster-status-warning (${warningHex}) must meet 4.5:1 on #f0f0f1`
	);
	assert.ok(
		contrastRatio(borderHex, '#ffffff') >= 4.5,
		`--ran-booster-control-border (${borderHex}) must meet 4.5:1 on #ffffff`
	);
	assert.ok(
		contrastRatio(borderHex, '#e5f3ff') >= 3.0,
		`--ran-booster-control-border (${borderHex}) must meet 3.0:1 on #e5f3ff hover/focus tint`
	);
	assert.match(
		settings,
		/\.ran-booster-source-choice__radio\s*\{[^}]*border:\s*2px solid var\(--ran-booster-control-border\);/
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
	assert.match(
		buttons,
		/@media\s*\(forced-colors:\s*active\)[\s\S]*\.ran-wp-ui-button\.is-solid:not\(:disabled,\s*\[aria-disabled="true"\]\)/
	);
	assert.match(
		primitives,
		/@media\s*\(forced-colors:\s*active\)[\s\S]*\.ran-booster-ui-dialog__tablist[\s\S]*\[role="tab"\]\[aria-selected="true"\]/
	);
	assert.match(
		provider,
		/@media\s*\(forced-colors:\s*active\)[\s\S]*\.ran-booster-provider-receiver__tablist[\s\S]*\[role="presentation"\][\s\S]*border-block-end:\s*2px solid Highlight;/
	);
	assert.match(
		provider,
		/@media\s*\(forced-colors:\s*active\)\s+and\s+\(hover:\s*hover\)[\s\S]*\.ran-booster-provider-receiver__tablist\s*>\s*\[role="tab"\]:not\(\[aria-selected="true"\],\s*\[data-disabled\]\):hover\s*\{\s*border-block-end-color:\s*Highlight;/
	);
	assert.match(
		tables,
		/@media\s*\(forced-colors:\s*active\)[\s\S]*\.ran-booster-repository-record--release[\s\S]*border-inline-start:\s*4px solid Highlight;/
	);
	assert.match(
		packages,
		/@media\s*\(forced-colors:\s*active\)[\s\S]*\.ran-booster-package-row--wordpress-active[\s\S]*border-inline-start-color:\s*Highlight;/
	);
	assert.match(
		settings,
		/@media\s*\(forced-colors:\s*active\)[\s\S]*\.ran-booster-source-choice__radio::after[\s\S]*border:\s*4px solid Highlight;/
	);
});

test('usage disclosure meets 24px minimum target height and narrow viewports wrap activity and lookup controls', () => {
	assert.match(
		provider,
		/\.ran-booster-usage-disclosure\s*>\s*summary\s*\{[^}]*min-block-size:\s*var\(--ran-booster-space-24\);/
	);
	assert.match(
		packages,
		/\.ran-booster-package-row__activity-summary\s*\{[^}]*white-space:\s*normal;/
	);
	assert.match(
		provider,
		/\.ran-booster-public-lookup-profile__controls\s*\{[^}]*flex-wrap:\s*wrap;/
	);
	assert.match(
		responsive,
		/@media screen and \(max-width:\s*480px\)[\s\S]*\.ran-booster-public-lookup-profile__controls/
	);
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

test('Transporter and onboarding forced-colors and no-JS contracts preserve borders, focus rings, and fallback visibility', () => {
	const forcedColorsBlocks = [
		...onboarding.matchAll(
			/@media\s*\(\s*forced-colors:\s*active\s*\)\s*\{([\s\S]*?)\n\}/g
		),
	]
		.map((match) => match[1])
		.join('\n');
	assert.ok(
		forcedColorsBlocks.length > 0,
		'Expected a @media (forced-colors: active) block in ran-booster-onboarding.css.'
	);

	const expandedRule = forcedColorsBlocks.match(
		/\.ran-booster-admin\s+\.ran-booster-portability__mode\[aria-expanded="true"\]\s*\{([^}]*)\}/
	);
	assert.ok(
		expandedRule,
		'Expected forced-colors rule for .ran-booster-portability__mode[aria-expanded="true"].'
	);
	assert.match(expandedRule[1], /\bborder-width:\s*2px;/);
	assert.match(expandedRule[1], /\bborder-color:\s*Highlight;/);
	assert.doesNotMatch(expandedRule[1], /\boutline\s*:/);
	assert.match(
		onboarding,
		/\.ran-booster-portability__mode[\s\S]*?:focus-visible[^{]*\{[^}]*\boutline:/
	);

	assert.match(
		forcedColorsBlocks,
		/\.ran-booster-onboarding__welcome-skip[\s\S]*?\{[^}]*\bborder-width:\s*2px;[^}]*\bborder-color:\s*ButtonBorder;[^}]*\bbackground-color:\s*ButtonFace;[^}]*\bcolor:\s*ButtonText;/
	);
	assert.match(
		forcedColorsBlocks,
		/\.ran-booster-onboarding__welcome-skip[\s\S]*?:focus-visible\s*\{[^}]*\boutline-color:\s*Highlight;/
	);

	assert.match(
		onboarding,
		/\.no-js[\s\S]*?\.ran-booster-portability__flow\[hidden\][\s\S]*?display:\s*block;/
	);
	assert.match(
		onboarding,
		/\.no-js\s+\.ran-booster-admin\s+\.ran-booster-portability\s+\.hide-if-no-js,\s*\.js\s+\.ran-booster-admin\s+\.ran-booster-portability\s+\.hide-if-js\s*\{\s*display:\s*none;\s*\}/
	);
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
	const assetsDir = new URL('../../assets/', import.meta.url);
	const stylesheets = [
		...fs
			.readdirSync(assetsDir)
			.filter((name) => name.endsWith('.css'))
			.map((name) => new URL(name, assetsDir)),
		...fs
			.readdirSync(new URL('ran-booster/', assetsDir))
			.filter((name) => name.endsWith('.css'))
			.map((name) => new URL(`ran-booster/${name}`, assetsDir)),
	];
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
		assert.ok(
			selector.includes(
				`:is(input, select, textarea)[aria-invalid="true"]${statePseudo}`
			),
			`Invalid-field ${state} border rule must target :is(input, select, textarea)[aria-invalid="true"]${statePseudo}`
		);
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
		assert.ok(
			selector.includes(
				':is(.ran-booster-admin, .ran-booster-ui-dialog-portal)'
			),
			`Invalid-field ${state} border rule must cover admin and dialog portal scopes`
		);
		for (const container of requiredContainers) {
			assert.ok(
				selector.includes(container),
				`Invalid-field ${state} border rule must include ${container}`
			);
		}
	}

	const spacingMatch = primitives.match(
		/([^{]+)\{\s*margin-block:\s*var\(--wpds-dimension-gap-sm\) 0;\s*\}/
	);
	assert.ok(spacingMatch, 'Expected static ValidityIndicator spacing rule.');
	const spacingSelector = spacingMatch[1].trim().replace(/\s+/g, ' ');
	assert.ok(
		spacingSelector.includes('p.ran-wp-ui-validity-indicator'),
		'ValidityIndicator spacing rule must target p.ran-wp-ui-validity-indicator'
	);
	assert.ok(
		spacingSelector.includes('.ran-booster-manual-setup__secret-form'),
		'ValidityIndicator spacing rule must cover .ran-booster-manual-setup__secret-form'
	);
	assert.ok(
		spacingSelector.includes('.ran-booster-portability__import-field'),
		'ValidityIndicator spacing rule must cover .ran-booster-portability__import-field'
	);
});
