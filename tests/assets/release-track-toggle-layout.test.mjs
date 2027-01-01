import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

/*
 * Every release-track control (Install Releases, Edit managed Releases and
 * Switch to Releases) shares the stacked switch layout used in Settings:
 * heading label on its own line, inline switch + Active/Inactive badge row
 * below it, and description paragraph below that. A horizontal flex override on
 * the create-pane fieldset placed the label beside the switch row and
 * shrink-wrapped the switch row tightly enough for the badge to wrap onto a
 * second line.
 */

const assetsDir = new URL('../../assets/', import.meta.url);
const partialsDir = new URL('../../assets/ran-booster/', import.meta.url);

const stripComments = (css) => css.replace(/\/\*[\s\S]*?\*\//g, '');
const parseRules = (css) =>
	[...css.matchAll(/([^{}]+)\{([^{}]*)\}/g)].map((match) => ({
		selector: match[1].replace(/\s+/g, ' ').trim(),
		body: match[2],
	}));
const readCss = (fileUrl) => stripComments(fs.readFileSync(fileUrl, 'utf8'));
const rulesOf = (fileUrl) => parseRules(readCss(fileUrl));
const mediaRules = (css, query) =>
	[
		...css.matchAll(
			new RegExp(
				`@media\\s+${query}\\s*\\{((?:[^{}]*\\{[^}]*\\})*[^{}]*)\\}`,
				'g'
			)
		),
	].flatMap((match) => parseRules(match[1]));

function assertRule(rules, selector, { match = [], omit = [], label } = {}) {
	const found = rules.find((rule) => rule.selector === selector);
	assert.ok(found, `${label || selector} rule is missing`);
	for (const pattern of match) {
		assert.match(found.body, pattern);
	}
	for (const pattern of omit) {
		assert.doesNotMatch(found.body, pattern);
	}
}

const releaseManagementRules = rulesOf(
	new URL('ran-booster-release-management.css', assetsDir)
);
const primitivesCss = readCss(new URL('25-admin-primitives.css', partialsDir));
const primitivesRules = parseRules(primitivesCss);
const packageSettingsCss = readCss(
	new URL('65-package-settings.css', partialsDir)
);
const packageSettingsRules = parseRules(packageSettingsCss);

test('no stylesheet lays out .ran-booster-release-track-control horizontally', () => {
	const cssFiles = [
		new URL('ran-booster-release-management.css', assetsDir),
		...fs
			.readdirSync(partialsDir)
			.filter((file) => file.endsWith('.css'))
			.map((file) => new URL(file, partialsDir)),
	];

	const offenders = [];
	for (const fileUrl of cssFiles) {
		for (const rule of rulesOf(fileUrl)) {
			if (
				/\.ran-booster-release-track-control(?:\s|$)/.test(
					rule.selector
				) &&
				(/display:\s*(?:inline-)?(?:flex|grid)\b/.test(rule.body) ||
					/flex-direction:\s*row\b/.test(rule.body))
			) {
				offenders.push(`${fileUrl.pathname}: ${rule.selector}`);
			}
		}
	}

	assert.deepEqual(offenders, []);
});

test('create-pane release track keeps picker sibling spacing without flex-row overrides', () => {
	const spacingRule = releaseManagementRules.find((rule) =>
		rule.selector.includes(
			'.ran-booster-release-pane--create .ran-booster-release-picker-field:not([hidden]) + .ran-booster-release-track-control'
		)
	);
	assert.ok(
		spacingRule,
		'create-pane picker-to-track spacing rule is missing'
	);
	assert.match(
		spacingRule.body,
		/margin-block-start:\s*var\(--ran-booster-space-16\);/
	);

	const staleOverrides = releaseManagementRules.filter(
		(rule) =>
			rule.selector.includes('.ran-booster-release-pane--create') &&
			rule.selector.includes('.ran-booster-release-track-control') &&
			!rule.selector.includes('.ran-booster-release-picker-field')
	);
	assert.deepEqual(
		staleOverrides.map((rule) => rule.selector),
		[]
	);
});

test('shared release-track and switch-row rules stack label above an inline toggle-and-badge row', () => {
	const sharedFieldsetReset = primitivesRules.find((rule) =>
		rule.selector.includes('.ran-booster-release-track-control')
	);
	assert.ok(
		sharedFieldsetReset,
		'shared .ran-booster-release-track-control fieldset reset rule is missing in 25-admin-primitives.css'
	);
	assert.match(sharedFieldsetReset.body, /min-inline-size:\s*0;/);
	assert.match(sharedFieldsetReset.body, /margin:\s*0;/);
	assert.match(sharedFieldsetReset.body, /padding:\s*0;/);
	assert.match(sharedFieldsetReset.body, /border:\s*0;/);
	assert.doesNotMatch(
		sharedFieldsetReset.body,
		/display:\s*(?:inline-)?(?:flex|grid)\b/
	);

	const expectedRules = [
		[
			'.ran-booster-admin .ran-booster-release-track-control > .description',
			{
				label: 'shared track description',
				match: [/margin-block:\s*var\(--ran-booster-space-8\)\s+0;/],
			},
		],
		[
			'.ran-booster-admin .ran-booster-settings__switch-label',
			{ label: 'shared switch label', match: [/display:\s*block;/] },
		],
		[
			'.ran-booster-admin .ran-booster-settings__switch-row',
			{
				label: 'shared switch row',
				match: [
					/display:\s*flex;/,
					/align-items:\s*center;/,
					/gap:\s*var\(--ran-booster-space-8\);/,
				],
				omit: [/flex-direction:\s*column/],
			},
		],
		[
			'.ran-booster-admin .ran-booster-settings__switch-row > [data-ran-booster-ui-switch]',
			{
				label: 'switch host flex item',
				match: [/flex:\s*0\s+0\s+auto;/],
			},
		],
		[
			'.ran-booster-admin [data-ran-booster-ui-switch]',
			{
				label: 'switch host inline-flex',
				match: [/display:\s*inline-flex;/, /align-items:\s*center;/],
			},
		],
		[
			'.ran-booster-admin [data-ran-booster-ui-switch] > [data-ran-booster-ui-switch-mount]:where(:not([hidden]))',
			{
				label: 'switch mount inline-flex',
				match: [/display:\s*inline-flex;/],
			},
		],
		[
			'.ran-booster-admin .ran-booster-settings__switch-row [data-ran-booster-badge]',
			{
				label: 'switch row badge',
				match: [/display:\s*inline-flex;/, /align-items:\s*center;/],
			},
		],
	];

	for (const [selector, spec] of expectedRules) {
		assertRule(packageSettingsRules, selector, spec);
	}
});

test('release track markup orders SwitchRow (label, inline switch row with badge) before description', () => {
	const displaySource = fs.readFileSync(
		new URL(
			'../../RAN/Admin/ReleaseManagement/ReleaseManagementDisplay.php',
			import.meta.url
		),
		'utf8'
	);
	const switchRowSource = fs.readFileSync(
		new URL('../../RAN/Admin/Component/SwitchRow.php', import.meta.url),
		'utf8'
	);
	const methodStart = displaySource.indexOf(
		'private function render_release_track('
	);
	assert.notEqual(methodStart, -1, 'render_release_track method is missing');
	const methodEnd = displaySource.indexOf('</fieldset>', methodStart);
	assert.notEqual(
		methodEnd,
		-1,
		'render_release_track fieldset end is missing'
	);
	const methodMarkup = displaySource.slice(methodStart, methodEnd);

	const switchCallPos = methodMarkup.indexOf('SwitchRow::print(');
	const kindPos = methodMarkup.indexOf("'release-channel'", switchCallPos);
	const descPos = methodMarkup.indexOf('class="description"');
	assert.ok(
		switchCallPos !== -1 && kindPos > switchCallPos,
		'render_release_track must delegate release-channel switch rendering to SwitchRow::print()'
	);
	assert.ok(descPos > kindPos, 'description must follow SwitchRow');

	let prev = 0;
	for (const [needle, message] of [
		['class="ran-booster-settings__switch-label"', 'switch label missing'],
		[
			'<div class="ran-booster-settings__switch-row">',
			'switch row must follow label',
		],
		[
			'data-ran-booster-ui-switch="',
			'switch host must sit inside switch row',
		],
		[
			'data-ran-booster-ui-switch-fallback',
			'fallback span must sit inside switch host',
		],
		['$badge_html', 'status badge must follow switch host'],
	]) {
		const pos = switchRowSource.indexOf(needle, prev);
		assert.ok(pos > prev, message);
		prev = pos;
	}
	assert.ok(
		switchRowSource.includes('StatusBadge::for_intent('),
		'SwitchRow must compose StatusBadge::for_intent()'
	);
	assert.match(
		switchRowSource,
		/\$badge_checked\s*\?\s*__\(\s*'Active',\s*'ran-booster'\s*\)\s*:\s*__\(\s*'Inactive',\s*'ran-booster'\s*\)/,
		'SwitchRow must emit Active/Inactive toggle pill labels'
	);
	assert.match(
		switchRowSource,
		/\$badge_checked\s*\?\s*'stable'\s*:\s*'draft'/,
		'SwitchRow must pair stable and draft intents for active/inactive toggle pills'
	);
	assert.equal(
		packageSettingsRules.some((rule) =>
			rule.selector.includes('[data-ran-booster-badge].is-stable-intent')
		),
		false,
		'65-package-settings.css must not repaint .is-stable-intent toggle badges'
	);
});

test('narrow-viewport switches uniformly scale to 24px across all switch kinds without affecting desktop', () => {
	const mobileRules = mediaRules(
		packageSettingsCss,
		'screen\\s+and\\s+\\(max-width:\\s*782px\\)'
	);
	const coarseMobileRules = mediaRules(
		packageSettingsCss,
		'screen\\s+and\\s+\\(max-width:\\s*782px\\)\\s+and\\s+\\(pointer:\\s*coarse\\)'
	);

	const tokenSelector = '.ran-booster-admin [data-ran-booster-ui-switch]';
	assertRule(mobileRules, tokenSelector, {
		label: 'mobile switch size-token',
		match: [/--wpds-dimension-size-2xs:\s*var\(--ran-booster-space-24\);/],
	});

	// Only the <= 782px shared switch rule may override --wpds-dimension-size-2xs.
	const allTokenOverrides = packageSettingsRules.filter((rule) =>
		/--wpds-dimension-size-2xs\s*:/.test(rule.body)
	);
	assert.deepEqual(
		allTokenOverrides.map((rule) => rule.selector),
		[tokenSelector]
	);

	const hitAreaSelector = `${tokenSelector} > [data-ran-booster-ui-switch-mount] button[role="switch"]::before`;
	assertRule(mobileRules, hitAreaSelector, {
		label: 'mobile switch hit-area',
		match: [/inset-block:/],
	});
	assertRule(coarseMobileRules, hitAreaSelector, {
		label: 'coarse-pointer mobile switch hit-area',
		match: [/inset-block:/],
	});
});

test('earlier releases disclosure inside release candidates keeps logical top spacing', () => {
	assertRule(
		releaseManagementRules,
		'.ran-booster-admin .ran-booster-release-candidates [data-ran-booster-ui-disclosure]',
		{
			label: 'earlier releases disclosure spacing',
			match: [/margin-block-start:\s*var\(--ran-booster-space-12\);/],
			omit: [/\bmargin-top\s*:/, /\bdisplay\s*:/],
		}
	);
});

test('transition choice cards converge onto shared .ran-booster-choice-card primitives and tone tokens (#2846)', () => {
	const displaySource = fs.readFileSync(
		new URL(
			'../../RAN/Admin/ReleaseManagement/ReleaseManagementDisplay.php',
			import.meta.url
		),
		'utf8'
	);
	assert.match(
		displaySource,
		/<label class="ran-booster-choice-card ran-booster-transition-card__choice">/
	);
	assert.match(displaySource, /class="ran-booster-choice-card__body"/);
	assert.match(displaySource, /class="ran-booster-choice-card__title"/);
	assert.match(displaySource, /class="ran-booster-choice-card__description"/);
	assert.doesNotMatch(
		displaySource,
		/ran-booster-transition-card__choice-(?:body|version|meta)/
	);

	assertRule(
		releaseManagementRules,
		'.ran-booster-choice-card.ran-booster-transition-card__choice',
		{
			label: 'converged transition choice card',
			match: [
				/--_cc-check:\s*none;/,
				/--_cc-pad-end:\s*var\(--ran-booster-space-8\);/,
				/min-block-size:\s*24px;/,
				/padding-block:\s*var\(--ran-booster-space-6\);/,
				/padding-inline-start:\s*var\(--ran-booster-space-8\);/,
			],
			omit: [
				/\bdisplay\s*:/,
				/\balign-items\s*:/,
				/\bborder\s*:/,
				/\bborder-radius\s*:/,
				/\bbackground(?:-color)?\s*:/,
				/\bcursor\s*:/,
			],
		}
	);
	assertRule(
		releaseManagementRules,
		'.ran-booster-transition-card .ran-booster-choice-card.ran-booster-transition-card__choice:has( input:checked )',
		{
			label: 'checked transition choice card suppression',
			match: [/--_cc-check:\s*none;/, /--_cc-ring:\s*none;/],
		}
	);
	for (const retired of [
		'.ran-booster-transition-card__choice-body',
		'.ran-booster-transition-card__choice-version',
		'.ran-booster-transition-card__choice-meta',
	]) {
		assert.equal(
			releaseManagementRules.some((rule) => rule.selector === retired),
			false,
			`${retired} should be retired in favor of .ran-booster-choice-card__*`
		);
	}
	for (const [tone, token] of [
		['mist', /var\(--ran-booster-brand-surface\)/],
		['amber', /#8a5a00/],
		['danger', /var\(--ran-booster-status-error-border\)/],
	]) {
		assertRule(
			releaseManagementRules,
			`.ran-booster-transition-card.is-tone-${tone} .ran-booster-transition-card__choice:has(input:checked)`,
			{
				label: `${tone} checked choice card`,
				match: [
					new RegExp(
						`--ran-booster-choice-accent:\\s*${token.source};`
					),
					/--_cc-bg:/,
				],
			}
		);
	}
});

test('dialog-portalled choice cards inherit shared primitive rules and forced-colors follows base rules', () => {
	const forcedIdx = primitivesCss.indexOf('@media (forced-colors: active)');
	const portalBaseIdx = primitivesCss.indexOf(
		'.ran-booster-ui-dialog-portal .ran-booster-choice-card,'
	);
	assert.ok(
		portalBaseIdx >= 0,
		'Missing dialog-portal choice-card base rule'
	);
	assert.ok(
		forcedIdx > portalBaseIdx,
		'@media (forced-colors: active) must follow base dialog-portal choice-card rules'
	);

	const portalStates = [
		/\.ran-booster-ui-dialog-portal\s+\.ran-booster-choice-card\[hidden\],/,
		/\.ran-booster-ui-dialog-portal\s+\.ran-booster-choice-card:focus-visible,/,
		/\.ran-booster-ui-dialog-portal\s+\.ran-booster-choice-card::after,/,
		/\.ran-booster-ui-dialog-portal\s+\.ran-booster-choice-card:not\([\s\S]*?:has\(input:disabled\)[\s\S]*?\):hover,/,
		/\.ran-booster-ui-dialog-portal\s+\.ran-booster-choice-card:is\([\s\S]*?:has\(input:checked\)[\s\S]*?\),/,
		/\.ran-booster-ui-dialog-portal\s+\.ran-booster-choice-card:is\([\s\S]*?:has\(input:disabled\)[\s\S]*?\),/,
	];
	for (const pattern of portalStates) {
		assert.match(primitivesCss, pattern);
	}

	const forcedBlock = primitivesCss.slice(forcedIdx);
	for (const pattern of [
		/\.ran-booster-ui-dialog-portal\s+\.ran-booster-choice-card:focus-visible,/,
		/\.ran-booster-ui-dialog-portal\s+\.ran-booster-choice-card,/,
		/\.ran-booster-ui-dialog-portal\s+\.ran-booster-choice-card::after,/,
		/\.ran-booster-ui-dialog-portal\s+\.ran-booster-choice-card:is\([\s\S]*?:has\(input:disabled\)[\s\S]*?\),/,
	]) {
		assert.match(forcedBlock, pattern);
	}
});

test('shared utility rules in 25-admin-primitives.css consolidate dialog footers, action rows, and fieldset resets', () => {
	const dialogFooterRule = primitivesRules.find(
		(rule) =>
			rule.selector.includes('.ran-booster-ui-dialog__actions') &&
			rule.selector.includes('.ran-booster-credential-modal__actions') &&
			rule.selector.includes('.ran-booster-switch-dialog__actions') &&
			rule.selector.includes('.ran-booster-manual-setup__footer')
	);
	assert.ok(
		dialogFooterRule,
		'Shared dialog-footer alignment rule is missing'
	);
	assert.match(dialogFooterRule.selector, /:where\(:not\(\[hidden\]\)\)/);
	assert.match(dialogFooterRule.body, /justify-content:\s*flex-end;/);

	const fieldsetResetRule = primitivesRules.find(
		(rule) =>
			rule.selector.includes('.ran-booster-package-source-shell') &&
			rule.selector.includes('.ran-booster-branch-settings') &&
			rule.selector.includes('.ran-booster-transition-card__choices')
	);
	assert.ok(fieldsetResetRule, 'Shared borderless fieldset reset is missing');
	assert.match(fieldsetResetRule.body, /min-inline-size:\s*0;/);
	assert.match(fieldsetResetRule.body, /border:\s*0;/);
});
