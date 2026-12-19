import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

/*
 * Every release-track control (Install Releases, Edit managed Releases and
 * Switch to Releases) shares the stacked switch layout used in Settings:
 * heading label on its own line, inline switch + On/Off badge row below it,
 * and description paragraph below that. A horizontal flex override on the
 * create-pane fieldset placed the label beside the switch row and shrink-wrapped
 * the switch row tightly enough for the badge to wrap onto a second line.
 */

const assetsDir = new URL('../../assets/', import.meta.url);
const partialsDir = new URL('../../assets/ran-booster/', import.meta.url);

const stripComments = (css) => css.replace(/\/\*[\s\S]*?\*\//g, '');
const rulesOf = (fileUrl) =>
	[
		...stripComments(fs.readFileSync(fileUrl, 'utf8')).matchAll(
			/([^{}]+)\{([^{}]*)\}/g
		),
	].map((match) => ({
		selector: match[1].replace(/\s+/g, ' ').trim(),
		body: match[2],
	}));

const releaseManagementRules = rulesOf(
	new URL('ran-booster-release-management.css', assetsDir)
);
const packageSettingsRules = rulesOf(
	new URL('65-package-settings.css', partialsDir)
);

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
				!/\.ran-booster-release-track-control(?:\s|$)/.test(
					rule.selector
				)
			) {
				continue;
			}
			if (
				/display:\s*(?:inline-)?(?:flex|grid)\b/.test(rule.body) ||
				/flex-direction:\s*row\b/.test(rule.body)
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
	const trackRule = packageSettingsRules.find(
		(rule) =>
			rule.selector ===
			'.ran-booster-admin .ran-booster-release-track-control'
	);
	assert.ok(
		trackRule,
		'shared .ran-booster-release-track-control rule is missing'
	);
	assert.match(trackRule.body, /min-inline-size:\s*0;/);
	assert.match(trackRule.body, /margin:\s*0;/);
	assert.doesNotMatch(
		trackRule.body,
		/display:\s*(?:inline-)?(?:flex|grid)\b/
	);

	const descriptionRule = packageSettingsRules.find(
		(rule) =>
			rule.selector ===
			'.ran-booster-admin .ran-booster-release-track-control > .description'
	);
	assert.ok(descriptionRule, 'shared track description rule is missing');
	assert.match(
		descriptionRule.body,
		/margin-block:\s*var\(--ran-booster-space-8\)\s+0;/
	);

	const labelRule = packageSettingsRules.find(
		(rule) =>
			rule.selector ===
			'.ran-booster-admin .ran-booster-settings__switch-label'
	);
	assert.ok(labelRule, 'shared switch label rule is missing');
	assert.match(labelRule.body, /display:\s*block;/);

	const rowRule = packageSettingsRules.find(
		(rule) =>
			rule.selector ===
			'.ran-booster-admin .ran-booster-settings__switch-row'
	);
	assert.ok(rowRule, 'shared switch row rule is missing');
	assert.match(rowRule.body, /display:\s*flex;/);
	assert.match(rowRule.body, /align-items:\s*center;/);
	assert.match(rowRule.body, /gap:\s*var\(--ran-booster-space-8\);/);
	assert.doesNotMatch(rowRule.body, /flex-direction:\s*column/);

	const switchHostInRowRule = packageSettingsRules.find(
		(rule) =>
			rule.selector ===
			'.ran-booster-admin .ran-booster-settings__switch-row > [data-ran-booster-ui-switch]'
	);
	assert.ok(switchHostInRowRule, 'switch host flex item rule is missing');
	assert.match(switchHostInRowRule.body, /flex:\s*0\s+0\s+auto;/);

	const switchHostRule = packageSettingsRules.find(
		(rule) =>
			rule.selector === '.ran-booster-admin [data-ran-booster-ui-switch]'
	);
	assert.ok(switchHostRule, 'switch host inline-flex rule is missing');
	assert.match(switchHostRule.body, /display:\s*inline-flex;/);
	assert.match(switchHostRule.body, /align-items:\s*center;/);

	const switchMountRule = packageSettingsRules.find(
		(rule) =>
			rule.selector ===
			'.ran-booster-admin [data-ran-booster-ui-switch] > [data-ran-booster-ui-switch-mount]:where(:not([hidden]))'
	);
	assert.ok(switchMountRule, 'switch mount inline-flex rule is missing');
	assert.match(switchMountRule.body, /display:\s*inline-flex;/);

	const badgeRule = packageSettingsRules.find(
		(rule) =>
			rule.selector ===
			'.ran-booster-admin .ran-booster-settings__switch-row [data-ran-booster-badge]'
	);
	assert.ok(badgeRule, 'switch row badge rule is missing');
	assert.match(badgeRule.body, /display:\s*inline-flex;/);
	assert.match(badgeRule.body, /align-items:\s*center;/);
});

test('release track markup orders label, inline switch row with badge, then description', () => {
	const displaySource = fs.readFileSync(
		new URL(
			'../../RAN/Admin/ReleaseManagement/ReleaseManagementDisplay.php',
			import.meta.url
		),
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
	const markup = displaySource.slice(methodStart, methodEnd);

	const labelPos = markup.indexOf(
		'class="ran-booster-settings__switch-label"'
	);
	const rowPos = markup.indexOf(
		'<div class="ran-booster-settings__switch-row">'
	);
	const switchPos = markup.indexOf(
		'data-ran-booster-ui-switch="release-channel"'
	);
	const badgePos = markup.indexOf('StatusBadge::print_intent(');
	const descPos = markup.indexOf('class="description"');

	assert.ok(labelPos > 0, 'switch label missing');
	assert.ok(rowPos > labelPos, 'switch row must follow label');
	assert.ok(switchPos > rowPos, 'switch host must sit inside switch row');
	assert.ok(badgePos > switchPos, 'status badge must follow switch host');
	assert.ok(descPos > badgePos, 'description must follow switch row');
});

test('narrow-viewport release-channel switch scales to 24px without affecting desktop or General switches', () => {
	const css = stripComments(
		fs.readFileSync(new URL('65-package-settings.css', partialsDir), 'utf8')
	);
	const mobileBlocks = [
		...css.matchAll(
			/@media\s+screen\s+and\s+\(max-width:\s*782px\)\s*\{((?:[^{}]*\{[^}]*\})*[^{}]*)\}/g
		),
	].map((match) => match[1]);
	const coarseMobileBlocks = [
		...css.matchAll(
			/@media\s+screen\s+and\s+\(max-width:\s*782px\)\s+and\s+\(pointer:\s*coarse\)\s*\{((?:[^{}]*\{[^}]*\})*[^{}]*)\}/g
		),
	].map((match) => match[1]);

	const parseRules = (block) =>
		[...block.matchAll(/([^{}]+)\{([^{}]*)\}/g)].map((match) => ({
			selector: match[1].replace(/\s+/g, ' ').trim(),
			body: match[2],
		}));

	const mobileRules = mobileBlocks.flatMap(parseRules);
	const coarseMobileRules = coarseMobileBlocks.flatMap(parseRules);

	const mobileTokenRule = mobileRules.find(
		(rule) =>
			rule.selector ===
			'.ran-booster-admin .ran-booster-release-track-control [data-ran-booster-ui-switch="release-channel"]'
	);
	assert.ok(
		mobileTokenRule,
		'mobile release-channel switch size-token rule is missing'
	);
	assert.match(
		mobileTokenRule.body,
		/--wpds-dimension-size-2xs:\s*var\(--ran-booster-space-24\);/
	);

	// No rule outside the <= 782px release-track scope may override --wpds-dimension-size-2xs.
	const allTokenOverrides = packageSettingsRules.filter((rule) =>
		/--wpds-dimension-size-2xs\s*:/.test(rule.body)
	);
	assert.deepEqual(
		allTokenOverrides.map((rule) => rule.selector),
		[
			'.ran-booster-admin .ran-booster-release-track-control [data-ran-booster-ui-switch="release-channel"]',
		]
	);

	const hitAreaSelector =
		'.ran-booster-admin .ran-booster-release-track-control [data-ran-booster-ui-switch="release-channel"] > [data-ran-booster-ui-switch-mount] button[role="switch"]::before';
	const mobileHitAreaRule = mobileRules.find(
		(rule) => rule.selector === hitAreaSelector
	);
	assert.ok(
		mobileHitAreaRule,
		'mobile release-channel hit-area rule missing'
	);
	assert.match(mobileHitAreaRule.body, /inset-block:/);

	const coarseHitAreaRule = coarseMobileRules.find(
		(rule) => rule.selector === hitAreaSelector
	);
	assert.ok(
		coarseHitAreaRule,
		'coarse-pointer mobile release-channel hit-area rule missing'
	);
	assert.match(coarseHitAreaRule.body, /inset-block:/);
});
