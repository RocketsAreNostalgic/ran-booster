import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';

const source = fs.readFileSync(
	new URL('../../assets/ran-booster-release-management.js', import.meta.url),
	'utf8'
);

const earlierDisclosureHelpers = source.slice(
	source.indexOf('const earlierReleasesDisclosure ='),
	source.indexOf('const initializeManagedReleaseBrowser =')
);

function declaration(name) {
	const start = source.indexOf(`\tconst ${name} = `);
	assert.notEqual(start, -1, `The ${name} declaration must exist.`);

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
				end = source.indexOf(';', index) + 1;
				break;
			}
		}
	}

	assert.notEqual(end, -1, `The ${name} declaration must be complete.`);

	return source.slice(start, end);
}

function topLevelDeclaration(name) {
	const start = source.indexOf(`const ${name} = `);
	assert.notEqual(start, -1, `The top-level ${name} declaration must exist.`);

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
				end = source.indexOf(';', index) + 1;
				break;
			}
		}
	}

	assert.notEqual(
		end,
		-1,
		`The top-level ${name} declaration must be complete.`
	);

	return source.slice(start, end);
}

function deferred() {
	let resolve;
	const promise = new Promise((next) => {
		resolve = next;
	});

	return { promise, resolve };
}

async function flush() {
	await new Promise((resolve) => setImmediate(resolve));
}

function observationNode() {
	return {
		hidden: true,
		children: [],
		dataset: {},
		textContent: '',
		addEventListener() {},
		append(...rows) {
			this.children.push(...rows);
		},
		replaceChildren() {
			this.children = [];
		},
		set innerHTML(value) {
			throw new Error(`Unexpected HTML sink: ${value}`);
		},
	};
}

const observationI18n = {
	i18n: {
		__: (text) => text,
		_n: (singular, plural, count) => (count === 1 ? singular : plural),
		sprintf: (text, ...values) =>
			text.replace(/%(\d+)\$[ds]/g, (_, index) =>
				String(values[Number(index) - 1])
			),
	},
};

test('listing observation renderer uses fixed reasons and text nodes, bounds samples and resets', () => {
	const render = Function(
		'document',
		'wp',
		`${earlierDisclosureHelpers}; return renderListingObservations;`
	)({ createElement: observationNode }, observationI18n);
	const target = observationNode();
	render(target, {
		search_exhausted: true,
		diagnostics: {
			scanned_count: 40,
			dropped_count: 40,
			truncated: true,
			drops: [
				{
					reason: 'release_metadata_invalid',
					tag: '<img onerror=evil()>',
				},
				{ reason: 'release_immutable_invalid', tag: null },
				{ reason: 'release_publication_invalid', tag: null },
				{ reason: 'release_page_invalid', tag: null },
				{ reason: 'release_draft', tag: null },
				{ reason: 'tag_not_version', tag: 'V1.2+RC.1' },
				{ reason: 'prerelease_not_allowed', tag: null },
				{ reason: 'constructor', tag: 'withheld_unknown' },
				{ reason: 'release_draft', tag: 'withheld_ninth' },
			],
		},
	});
	const text = target.children.map((row) => row.textContent).join('\n');
	assert.equal(target.hidden, false);
	assert.match(text, /search stopped at its limit/);
	assert.match(text, /40 release records checked; 40 skipped/);
	assert.match(text, /<img onerror=evil\(\)>: Release metadata is invalid/);
	assert.match(
		text,
		/V1.2\+RC.1: The release tag is not an accepted version/
	);
	assert.match(text, /sample is incomplete/);
	assert.doesNotMatch(
		text,
		/withheld_unknown|withheld_ninth|8 newest|Enter a tag/
	);
	render(target, {
		candidates: [],
		search_exhausted: false,
		diagnostics: null,
	});
	assert.equal(target.children.length, 1);
	assert.match(target.children[0].textContent, /details are unavailable/);
	render(target);
	assert.equal(target.hidden, true);
	assert.equal(target.children.length, 0);
});

test('managed empty-list loader preserves current observations and ignores stale responses while prospective install hides them', async () => {
	assert.doesNotMatch(
		declaration('listCandidates'),
		/renderListingObservations/
	);
	assert.doesNotMatch(
		declaration('showUnavailable'),
		/renderListingObservations/
	);
	const picker = 'managed';
	const observations = observationNode();
	const pending = [];
	const load = Function(
		'document',
		'wp',
		'observations',
		'request',
		`
			${earlierDisclosureHelpers}
			let sequence=0, requestSequence=0, selected=null; const window={}; const branch=false;
			const candidateList=document.createElement('div'), candidates={hidden:true}; const review=null;
			const form={querySelector:()=>({value:'example'}),getAttribute:()=>'1'};
			const hasSubdirectory=()=>false, providerSupported=()=>true, isRepositoryFound=()=>true;
			const forceBranchForSubdirectory=()=>{}, forceBranchForUnsupportedProvider=()=>{};
			const clearChosen=()=>{}, clearError=()=>{}, setListBusy=()=>{}, syncReviewButton=()=>{}; const { __, sprintf } = wp.i18n;
			const showPlaceholder=()=>{}, setStatus=()=>{}, setChecking=()=>{}, showUnavailable=()=>{}, showError=()=>{};
			const showCandidates=()=>{}, inspect=()=>{}, showWaitingForRepository=()=>{};
			const candidateElements=new Map(); let selectedOutcome=null;
			${declaration('list')}
			return list;
		`
	)(
		{
			createElement: observationNode,
			createTextNode: (textContent) => ({ textContent }),
		},
		observationI18n,
		observations,
		() => {
			const next = deferred();
			pending.push(next);
			return next.promise;
		}
	);
	const response = (count) => ({
		successful: picker === 'managed',
		code: 'no_releases',
		data: {
			candidates: [],
			search_exhausted: true,
			diagnostics: {
				scanned_count: count,
				dropped_count: count,
				drops: [],
				truncated: true,
			},
		},
	});
	const first = load();
	pending[0].resolve(response(3));
	await first;
	assert.equal(observations.hidden, false);
	assert.match(
		observations.children[1].textContent,
		/3 release records checked/
	);
	const old = load();
	assert.equal(observations.hidden, true);
	assert.equal(observations.children.length, 0);
	const fresh = load();
	pending[2].resolve(response(4));
	await fresh;
	pending[1].resolve(response(2));
	await old;
	assert.match(
		observations.children[1].textContent,
		/4 release records checked/
	);
	const failed = load();
	pending[3].resolve({
		successful: false,
		code: 'unable_to_check',
		data: {},
	});
	await failed;
	assert.equal(observations.hidden, true);
	assert.equal(observations.children.length, 0);
	for (const count of [0, 1]) {
		for (const stopped of [false, true]) {
			const next = load();
			pending.at(-1).resolve({
				successful: true,
				code: count ? 'release_candidates_available' : 'no_releases',
				data: {
					candidates: count
						? [
								{
									release_id: '1',
									version: '1.0.0',
									tag: 'v1.0.0',
									prerelease: false,
									version_relationship: 'newer',
								},
							]
						: [],
					search_exhausted: stopped,
					diagnostics: null,
				},
			});
			await next;
			const text = observations.children
				.map((row) => row.textContent)
				.join('\n');
			assert.equal(/details are unavailable/.test(text), count === 0);
			assert.equal(/search stopped at its limit/.test(text), stopped);
			assert.equal(observations.hidden, count === 1 && !stopped);
			assert.equal(
				observations.children.length,
				Number(count === 0) + Number(stopped)
			);
		}
	}
});

test('client hydration updates the Releases source card badge, subtitle, accessibility, and unavailable state cleanly', () => {
	assert.match(
		declaration('setChoiceState'),
		/^\s*const setChoiceState = \(state\) =>/
	);
	assert.doesNotMatch(
		source,
		/Choose repository first|Stable by default|Choose another'|Branch only|Check failed|Checking repository…|Inspected'|Repository root required|Git provider capability unavailable|%d available|Releases unavailable:|Recommended|Latest: v%s/
	);
	assert.match(
		declaration('syncReleaseCardAccessibility'),
		/aria-labelledby[\s\S]*aria-describedby[\s\S]*removeAttribute\?\.\('title'\)[\s\S]*removeAttribute\?\.\('aria-label'\)/
	);
	assert.match(
		declaration('updateAdvancedSummary'),
		/advancedSummary\.textContent = wp\.i18n\.sprintf\([\s\S]*Releases · %s/
	);
	assert.match(declaration('releaseCardSubtitle'), /v%1\$s · %2\$s/);
	assert.match(declaration('showCandidates'), /'Selected'[\s\S]*'Available'/);
	assert.match(
		declaration('showUnavailable'),
		/No releases published yet\. Install on Branch; this %s's settings will show how to set up releases\./
	);
	assert.match(declaration('showUnavailable'), /'No releases'/);
	assert.match(
		declaration('setCardBadge'),
		/ran-wp-ui-text is-body-sm ran-wp-ui-badge is-\$\{intent\}-intent/
	);
});

test('release management stays parseable beside another WordPress i18n alias user', () => {
	assert.doesNotThrow(() => {
		new Function('wp', 'const { __, sprintf } = wp.i18n;\n' + source);
	});
	assert.doesNotMatch(source, /^const \{ __, sprintf \} = wp\.i18n;/m);
	assert.match(
		source,
		/const initializeManagedReleaseBrowser = \(managedBrowser\) => \{\n\tconst \{ __, sprintf \} = wp\.i18n;/
	);
});

test('selected release track maps to the stored release channel', () => {
	assert.match(
		declaration('releaseChannel'),
		/channelControl\?\.querySelector\(\s*'\[data-ran-booster-release-channel\]:checked'[\s\S]*\.value === 'prerelease'/
	);
	assert.match(
		source,
		/channelControl\?\.addEventListener\('change', \(\) => \{\s*scheduleDiscovery\(\{ autoSelect: false \}\);/
	);
});

test('branch release track selection updates only its local disclosure summary', () => {
	const updateReleaseTrackSummary = Function(
		`"use strict"; ${declaration('syncUseReleasesState')} ${declaration('updateReleaseTrackSummary')} return updateReleaseTrackSummary;`
	)();
	globalThis.document = { querySelector: () => null };
	const badge = {
		textContent: 'Stable track',
		dataset: {
			ranBoosterTrackStableLabel: 'Stable track',
			ranBoosterTrackPreviewLabel: 'Preview track',
			ranBoosterTrackStableShort: 'Stable',
			ranBoosterTrackPreviewShort: 'Preview',
			ranBoosterTrackShort: 'Stable',
		},
	};
	const disclosure = {
		querySelector(selector) {
			return selector === '[data-ran-booster-release-track-summary]'
				? badge
				: null;
		},
	};
	const toggle = (checked, trackDisclosure = disclosure) => ({
		type: 'checkbox',
		checked,
		value: 'prerelease',
		matches(selector) {
			return selector === '[data-ran-booster-release-channel]';
		},
		closest(selector) {
			if (
				selector ===
				'#ran-booster-release-track-settings, [data-ran-booster-ui-disclosure="package-release-track"]'
			) {
				return trackDisclosure;
			}
			return null;
		},
	});

	try {
		updateReleaseTrackSummary({ target: toggle(true) });
		assert.equal(badge.textContent, 'Preview track');
		assert.equal(badge.dataset.ranBoosterTrackShort, 'Preview');
		updateReleaseTrackSummary({ target: toggle(false) });
		assert.equal(badge.textContent, 'Stable track');
		assert.equal(badge.dataset.ranBoosterTrackShort, 'Stable');
		updateReleaseTrackSummary({ target: { matches: () => false } });
		updateReleaseTrackSummary({ target: toggle(true, null) });
		assert.equal(badge.textContent, 'Stable track');
	} finally {
		delete globalThis.document;
	}
});

test('prospective client contains no managed release track dirty-state behavior', () => {
	assert.doesNotMatch(source, /ran-booster-release-track-save/);
	assert.doesNotMatch(source, /ranBoosterInitialReleaseChannel/);
	assert.match(
		source,
		/htmx:afterSwap[\s\S]*initializeManagedReleaseBrowserAfterSwap/
	);
});

test('loading state is carried by the stable release pane instead of a spinner', () => {
	assert.doesNotMatch(source, /release-status-spinner/);
	assert.match(
		source,
		/setup\.classList\.toggle\('is-checking', opts\.checking === true\)/
	);
	assert.match(source, /setup\.setAttribute\(\s*'aria-busy',/);
	assert.match(
		source,
		/status\.classList\?\.toggle\(\s*'screen-reader-text',\s*opts\.screenReaderOnly === true/
	);
	assert.match(
		declaration('setChoiceState'),
		/ran-booster-enhanced-mutation__submitter--busy/
	);
	assert.match(declaration('setChoiceState'), /ran-booster-update-is-active/);
});

test('loading candidates populates the Release select with #1598 names without speculative inspection, updates card badge/subtitle, and auto-selects Releases', () => {
	const releaseSelect = {
		children: [],
		value: '',
		append(option) {
			this.children.push(option);
		},
		replaceChildren() {
			this.children = [];
		},
	};
	const visualCalls = [];
	const selectedSources = [];
	let summarySyncCalls = 0;
	let badgeSyncCalls = 0;
	let blockedState = null;
	const document = {
		createElement(tagName) {
			assert.equal(tagName, 'option');
			return { value: '', textContent: '' };
		},
	};
	const createHarness = Function(
		'document',
		'releaseSelect',
		'candidates',
		'releaseChannel',
		'includesPrereleases',
		'currentCandidatesKey',
		'clearReleaseFieldError',
		'clearInstallErrorNotice',
		'setChoiceState',
		'setReleaseCardVisual',
		'setStatus',
		'showUnavailable',
		'setHidden',
		'setReleaseInstallBlocked',
		'selectSourceCard',
		'syncSelectionBadges',
		'emitInstallSummarySync',
		'wp',
		`"use strict";
		const staticDescription = 'Install from published releases.';
		let loadedCandidates = [];
		let loadedCandidatesKey = '';
		let loadedRepositoryKey = '';
		let selectedRelease = null;
		let userSelectedReleaseId = '';
		let releaseSelected = false;
		let userSelectedSource = false;
		const currentRepositoryKey = () => 'gh\\nowner/repo\\n';
		${declaration('setReleaseSelectBusy')}
		${declaration('releaseCardSubtitle')}
		${declaration('formatCandidateOptionLabel')}
		${declaration('showCandidates')}
		return {
			showCandidates,
			state: () => ({ loadedCandidates, selectedRelease }),
		};`
	)(
		document,
		releaseSelect,
		{ hidden: true },
		() => 'prerelease',
		() => true,
		() => 'gh\nowner/repo\n\nprerelease',
		() => {},
		() => {},
		() => {},
		(visual) => {
			visualCalls.push(visual);
		},
		() => {},
		() => {},
		() => {},
		(blocked) => {
			blockedState = blocked;
		},
		(sourceName) => {
			selectedSources.push(sourceName);
		},
		() => {
			badgeSyncCalls += 1;
		},
		() => {
			summarySyncCalls += 1;
		},
		{
			i18n: {
				__(text) {
					return text;
				},
				_n(singular, plural, count) {
					return count === 1 ? singular : plural;
				},
				sprintf(template, ...values) {
					let index = 0;
					return template.replace(/%(?:\d+\$)?[ds]/g, function () {
						const value = values[index];
						index += 1;
						return String(value);
					});
				},
			},
		}
	);

	createHarness.showCandidates(
		{
			candidates: [
				{
					release_id: 'r1',
					tag: 'v0.3.1-beta.1',
					version: '0.3.1-beta.1',
					prerelease: true,
				},
				{
					release_id: 'r2',
					tag: 'v0.3.0',
					version: '0.3.0',
					prerelease: false,
				},
				{
					release_id: 'r3',
					tag: 'v0.2.9-rc.1',
					version: '0.2.9-rc.1',
					prerelease: true,
				},
				{
					release_id: 'r4',
					tag: 'v0.2.0',
					version: '0.2.0',
					prerelease: false,
				},
			],
		},
		{ autoSelect: true }
	);

	assert.equal(createHarness.state().selectedRelease.id, 'r1');
	assert.equal(createHarness.state().selectedRelease.version, '0.3.1-beta.1');
	assert.equal(createHarness.state().selectedRelease.channel, 'prerelease');
	assert.equal(releaseSelect.value, 'r1');
	assert.deepEqual(
		releaseSelect.children.map((option) => option.textContent),
		[
			'0.3.1-beta.1 · Latest pre-release',
			'0.3.0 · Latest stable',
			'0.2.9-rc.1 · Pre-release',
			'0.2.0',
		]
	);
	assert.deepEqual(visualCalls.at(-1), {
		description: 'v0.3.1-beta.1 · Preview track',
		badge: 'Selected',
		badgeIntent: 'informational',
	});
	assert.equal(blockedState, false);
	assert.deepEqual(selectedSources, ['release_asset']);
	assert.equal(badgeSyncCalls, 1);
	assert.equal(summarySyncCalls, 1);
});

test('a failed check-at-Install names the version, says no files were changed, focuses Release select, and offers Branch unless Branch is paused', () => {
	assert.match(
		declaration('inspectAndInstallRelease'),
		/showCandidateUnavailable\(response\.code, response\.data\)/
	);
	assert.doesNotMatch(
		declaration('showCandidateUnavailable'),
		/replaceChildren/
	);

	const runFailure = (code, data, branchPaused = false) => {
		let revealed = 0;
		let focused = 0;
		const selectAttrs = new Map([
			['aria-describedby', 'ran-booster-release-select-help-plugin'],
		]);
		const releaseSelect = {
			getAttribute: (name) => selectAttrs.get(name) ?? null,
			setAttribute: (name, value) => selectAttrs.set(name, value),
			focus: () => {
				focused += 1;
			},
		};
		const releaseFieldError = {
			id: 'ran-booster-release-select-error-plugin',
			hidden: true,
		};
		const releaseFieldErrorText = { textContent: '' };
		const releaseFieldActions = { hidden: true };
		const candidates = { hidden: true };
		const notices = [];
		const announcements = [];
		const fn = Function(
			'config',
			'wp',
			'window',
			'selectedRelease',
			'isBranchPaused',
			'releaseSelect',
			'releaseFieldError',
			'releaseFieldErrorText',
			'releaseFieldActions',
			'candidates',
			'revealReleaseAdvancedDisclosure',
			'setHidden',
			'showInstallErrorNotice',
			'rateLimitMessage',
			`"use strict";
			${topLevelDeclaration('providerFailureMessage')}
			${declaration('releaseFieldErrorMessage')}
			${declaration('showCandidateUnavailable')}
			return showCandidateUnavailable;`
		)(
			{ type: 'plugin' },
			{
				i18n: {
					__: (text) => text,
					sprintf: (template, ...values) => {
						let i = 0;
						return template.replace(/%(?:(\d+)\$)?s/g, (_, idx) =>
							String(
								idx !== undefined
									? values[Number(idx) - 1]
									: values[i++]
							)
						);
					},
				},
			},
			{
				ranBoosterAnnounce: (msg, politeness) =>
					announcements.push([msg, politeness]),
			},
			{ id: 'r1', tag: 'v0.3.0', version: '0.3.0' },
			() => branchPaused,
			releaseSelect,
			releaseFieldError,
			releaseFieldErrorText,
			releaseFieldActions,
			candidates,
			() => {
				revealed += 1;
			},
			(el, hidden) => {
				if (el) {
					el.hidden = hidden;
				}
			},
			(msg) => notices.push(msg),
			() => 'Rate limited.'
		);
		fn(code, data);
		return {
			announcements,
			candidates,
			focused,
			notices,
			releaseFieldActions,
			releaseFieldError,
			releaseFieldErrorText,
			revealed,
			selectAttrs,
		};
	};

	const digest = runFailure('release_invalid', {
		rejection_reason: 'digest_missing',
	});
	assert.equal(digest.revealed, 1);
	assert.equal(digest.focused, 1);
	assert.equal(digest.candidates.hidden, false);
	assert.equal(digest.releaseFieldError.hidden, false);
	assert.equal(digest.releaseFieldActions.hidden, false);
	assert.equal(digest.selectAttrs.get('aria-invalid'), 'true');
	assert.equal(
		digest.selectAttrs.get('aria-describedby'),
		'ran-booster-release-select-error-plugin ran-booster-release-select-help-plugin'
	);
	assert.match(digest.releaseFieldErrorText.textContent, /Version v0\.3\.0/);
	assert.match(digest.releaseFieldErrorText.textContent, /checksum/i);
	assert.match(
		digest.releaseFieldErrorText.textContent,
		/No files were changed\./
	);
	assert.match(digest.releaseFieldErrorText.textContent, /or use Branch/);
	assert.deepEqual(digest.notices, []);

	const pausedDigest = runFailure(
		'release_invalid',
		{ rejection_reason: 'digest_missing' },
		true
	);
	assert.equal(pausedDigest.releaseFieldActions.hidden, true);
	assert.doesNotMatch(
		pausedDigest.releaseFieldErrorText.textContent,
		/or use Branch/
	);
	assert.match(
		pausedDigest.releaseFieldErrorText.textContent,
		/No files were changed\./
	);

	const mismatch = runFailure('release_invalid', {
		rejection_reason: 'package_identity_mismatch',
	});
	assert.equal(mismatch.revealed, 1);
	assert.equal(mismatch.focused, 1);
	assert.equal(mismatch.releaseFieldError.hidden, false);
	assert.equal(mismatch.releaseFieldActions.hidden, false);
	assert.match(
		mismatch.releaseFieldErrorText.textContent,
		/Version v0\.3\.0/
	);
	assert.match(
		mismatch.releaseFieldErrorText.textContent,
		/No files were changed\./
	);

	const network = runFailure('unable_to_check', {});
	assert.equal(network.revealed, 0);
	assert.equal(network.focused, 0);
	assert.equal(network.notices.length, 1);
});

test('a release that holds the other package type links that Install form, prefilled, except when connecting', () => {
	const run = ({ type, linking = '', repository = 'owner/<b>repo&x' }) => {
		const children = [];
		const releaseFieldErrorText = {
			textContent: '',
			append: (...nodes) => children.push(...nodes),
		};
		const releaseFieldActions = { hidden: true };
		const announcements = [];
		const form = {
			querySelector: (selector) => {
				if (selector.includes('dry-run')) {
					return linking ? { type: linking } : null;
				}
				if (selector === '[name="ran_booster[repository]"]') {
					return { value: ` ${repository} ` };
				}
				return null;
			},
		};
		const fn = Function(
			'config',
			'wp',
			'window',
			'document',
			'setup',
			'form',
			'selectedProvider',
			'selectedRelease',
			'isBranchPaused',
			'isConnecting',
			'releaseSelect',
			'releaseFieldError',
			'releaseFieldErrorText',
			'releaseFieldActions',
			'candidates',
			'revealReleaseAdvancedDisclosure',
			'setHidden',
			'showInstallErrorNotice',
			'rateLimitMessage',
			`"use strict";
			${declaration('otherTypeInstallUrl')}
			${declaration('appendOtherTypeInstallLink')}
			${declaration('releaseFieldErrorMessage')}
			${declaration('showCandidateUnavailable')}
			return showCandidateUnavailable;`
		)(
			{ type },
			{ i18n: { __: (text) => text, sprintf: (text) => text } },
			{
				location: { href: 'https://example.test/wp-admin/admin.php' },
				ranBoosterAnnounce: (msg) => announcements.push(msg),
			},
			{ createElement: (tag) => ({ tag, href: '', textContent: '' }) },
			{
				dataset: {
					ranBoosterReleaseOtherInstallUrl:
						'https://example.test/wp-admin/admin.php?page=ran-booster-' +
						(type === 'theme' ? 'plugins' : 'themes') +
						'-create',
				},
			},
			form,
			() => 'gh',
			{ id: 'r1', tag: 'v0.3.0', version: '0.3.0' },
			() => false,
			() => Boolean(linking === 'connect'),
			null,
			{ id: 'error', hidden: true },
			releaseFieldErrorText,
			releaseFieldActions,
			{ hidden: true },
			() => {},
			(el, hidden) => {
				if (el) {
					el.hidden = hidden;
				}
			},
			() => {},
			() => ''
		);
		fn('release_invalid', { rejection_reason: 'package_type_mismatch' });
		return {
			announcements,
			children,
			releaseFieldActions,
			text: releaseFieldErrorText.textContent,
		};
	};

	const plugin = run({ type: 'plugin' });
	assert.equal(plugin.text, 'This repository holds a theme.');
	assert.equal(plugin.children.length, 3);
	assert.equal(plugin.children[0], ' Install it from ');
	assert.equal(plugin.children[1].tag, 'a');
	assert.equal(plugin.children[1].textContent, 'Install a theme');
	const url = new URL(plugin.children[1].href);
	assert.equal(url.searchParams.get('page'), 'ran-booster-themes-create');
	assert.equal(url.searchParams.get('provider'), 'gh');
	assert.equal(url.searchParams.get('return_repository'), 'owner/<b>repo&x');
	assert.doesNotMatch(plugin.children[1].href, /[<>]/);
	assert.equal(plugin.children[2], '.');
	assert.equal(plugin.releaseFieldActions.hidden, true);
	assert.deepEqual(plugin.announcements, [
		'This repository holds a theme. Install it from Install a theme.',
	]);

	const theme = run({ type: 'theme' });
	assert.equal(theme.text, 'This repository holds a plugin.');
	assert.equal(theme.children[1].textContent, 'Install a plugin');
	assert.equal(
		new URL(theme.children[1].href).searchParams.get('page'),
		'ran-booster-plugins-create'
	);

	for (const linking of ['hidden', 'checkbox', 'connect']) {
		const connect = run({ type: 'plugin', linking });
		assert.equal(connect.text, 'This repository holds a theme.');
		assert.deepEqual(connect.children, []);
		assert.deepEqual(connect.announcements, [
			'This repository holds a theme.',
		]);
	}
});

test('final install submits the shared Core create form', () => {
	const installRelease = declaration('installRelease');

	assert.match(installRelease, /event\?\.preventDefault\?\.\(\)/);
	assert.match(installRelease, /form\.elements\.namedItem\(name\)/);
	assert.match(
		installRelease,
		/form\.setAttribute\('hx-post', config\.adminPostUrl\)/
	);
	assert.match(
		installRelease,
		/form\.elements\.namedItem\('ran_booster\[action\]'\)/
	);
	assert.match(installRelease, /branchActionWasDisabled/);
	assert.match(installRelease, /branchAction\.disabled = true/);
	assert.match(installRelease, /form\.requestSubmit\(install\)/);
	assert.doesNotMatch(installRelease, /document\.createElement\('form'\)/);
	assert.doesNotMatch(installRelease, /\.submit\(\)/);
});

test('Core source events drive release discovery without duplicating tab state', () => {
	assert.match(
		declaration('chooseRelease'),
		/releaseSelected = true;[\s\S]*listCandidates\(\{ autoSelect: false \}\);/
	);
	assert.match(
		declaration('chooseBranch'),
		/releaseSelected = false;[\s\S]*requestSequence \+= 1;/
	);
	assert.match(
		source,
		/form\.addEventListener\('ran-booster:package-source-changed'/
	);
	assert.doesNotMatch(
		source,
		/setHidden\(branchPane|setAttribute\('aria-selected'/
	);
});

test('a configured subdirectory makes Published releases unavailable and keeps Branch usable', () => {
	assert.match(
		declaration('hasSubdirectory'),
		/\[name="ran_booster\[subdirectory\]"\][\s\S]*\.value\?\.trim\(\)/
	);
	assert.match(
		declaration('setChoiceState'),
		/state === 'subdirectory'[\s\S]*'is-unavailable'[\s\S]*state === 'subdirectory'/
	);
	assert.match(
		declaration('showSubdirectoryUnsupported'),
		/Published releases require the repository root\. Branch supports the configured subdirectory\./
	);
	assert.match(
		declaration('forceBranchForSubdirectory'),
		/selectSourceCard\('branch', moveFocus\);/
	);
	assert.match(
		declaration('setChoiceState'),
		/syncReleaseCardAccessibility\(\);/
	);
	assert.doesNotMatch(
		declaration('setChoiceState'),
		/setAttribute\('title'|setAttribute\('aria-label'/
	);
	assert.match(
		declaration('chooseRelease'),
		/getAttribute\('aria-disabled'\) === 'true'/
	);
	assert.match(
		declaration('listCandidates'),
		/if \(hasSubdirectory\(\)\) \{\s*forceBranchForSubdirectory\(false\);\s*return;/
	);
	assert.match(
		declaration('scheduleDiscovery'),
		/if \(hasSubdirectory\(\)\) \{\s*forceBranchForSubdirectory\(false\);\s*return;/
	);

	const hasSubdirectory = Function(
		'form',
		`"use strict"; ${declaration('hasSubdirectory')} return hasSubdirectory;`
	);
	assert.equal(
		hasSubdirectory({
			querySelector: () => ({ value: ' packages/example ' }),
		})(),
		true
	);
	assert.equal(
		hasSubdirectory({ querySelector: () => ({ value: '   ' }) })(),
		false
	);
	assert.equal(hasSubdirectory({ querySelector: () => null })(), false);
});

test('an active Published releases choice returns to Branch when a subdirectory appears', () => {
	let focused = 0;
	let clicked = 0;
	let unavailable = 0;
	const releaseChoice = {
		getAttribute: (name) => (name === 'aria-pressed' ? 'true' : null),
	};
	const branchChoice = {
		getAttribute: () => 'false',
		focus: () => {
			focused += 1;
		},
		click: () => {
			clicked += 1;
		},
	};
	const forceBranch = Function(
		'releaseChoice',
		'branchChoice',
		'showSubdirectoryUnsupported',
		`"use strict";
		let releaseSelected = true;
		let programmaticSourceSwitch = false;
		${declaration('selectSourceCard')}
		${declaration('forceBranchForSubdirectory')}
		return forceBranchForSubdirectory;`
	)(releaseChoice, branchChoice, () => {
		unavailable += 1;
	});

	forceBranch();

	assert.equal(unavailable, 1);
	assert.equal(focused, 1);
	assert.equal(clicked, 1);
});

test('subdirectory input and change events refresh published-release availability', () => {
	assert.match(source, /\[name="ran_booster\[subdirectory\]"\]/);
	assert.match(
		source,
		/form\.addEventListener\('input', repositoryContextChanged\)/
	);
	assert.match(
		source,
		/form\.addEventListener\('change', repositoryContextChanged\)/
	);
});

test('changing channel invalidates the exact candidate and ignores a stale candidate list', async () => {
	const requests = [];
	const requestChannels = [];
	let channel = 'stable';
	const presentedLists = [];
	const candidates = { hidden: false };
	const repository = { value: 'RocketsAreNostalgic/example-plugin' };
	const form = {
		getAttribute: (name) =>
			name === 'data-ran-booster-repository-found' ? '1' : null,
		querySelector() {
			return repository;
		},
	};
	const window = {
		clearTimeout() {},
		setTimeout(callback) {
			callback();
			return 1;
		},
	};
	const request = () => {
		const pending = deferred();
		requests.push(pending);
		requestChannels.push(channel);
		return pending.promise;
	};
	const setHidden = (element, hidden) => {
		element.hidden = hidden;
	};
	const showCandidates = (data) => presentedLists.push(data);

	const createHarness = Function(
		'form',
		'window',
		'request',
		'setHidden',
		'candidates',
		'releaseChannel',
		'showCandidates',
		'setChecking',
		'showUnavailable',
		'showWaitingForRepository',
		'updateAdvancedSummary',
		'syncBranchCardMeta',
		'clearReleaseFieldError',
		'clearInstallErrorNotice',
		'isRepositoryFound',
		'hasSubdirectory',
		'forceBranchForSubdirectory',
		'providerSupported',
		'forceBranchForUnsupportedProvider',
		`"use strict";
		const observations = null, renderListingObservations = () => {};
		let requestSequence = 0;
		let installInFlight = false;
		let activeInspectBusy = null;
		let loadedCandidates = [];
		let loadedCandidatesKey = '';
		let loadedRepositoryKey = 'gh\\nRocketsAreNostalgic/example-plugin\\n';
		let userSelectedReleaseId = '';
		const releaseSelect = null;
		const currentRepositoryKey = () => 'gh\\nRocketsAreNostalgic/example-plugin\\n';
		${declaration('setReleaseSelectBusy')}
		let selectedRelease = {
			id: 7,
			tag: 'v1.0.0',
			version: '1.0.0',
			channel: 'stable',
			fingerprint: 'v2:${'a'.repeat(64)}'
		};
		let releaseSelected = true;
		let discoveryTimer = null;
		${declaration('listCandidates')}
		${declaration('scheduleDiscovery')}
		return {
			listCandidates,
			scheduleDiscovery,
			state: () => ({ requestSequence, selectedRelease })
		};`
	);
	const harness = createHarness(
		form,
		window,
		request,
		setHidden,
		candidates,
		() => channel,
		showCandidates,
		() => {},
		() => {},
		() => {},
		() => {},
		() => {},
		() => {},
		() => {},
		() => true,
		() => false,
		() => {},
		() => true,
		() => {}
	);

	const staleCandidates = harness.listCandidates();
	assert.deepEqual(requestChannels, ['stable']);

	channel = 'prerelease';
	harness.scheduleDiscovery();

	assert.deepEqual(requestChannels, ['stable', 'prerelease']);
	assert.equal(harness.state().selectedRelease, null);

	requests[0].resolve({
		successful: true,
		code: 'release_candidates_available',
		data: {
			candidates: [{ release_id: 7, tag: 'v1.0.0', version: '1.0.0' }],
		},
	});
	await staleCandidates;

	assert.equal(harness.state().selectedRelease, null);
	assert.deepEqual(presentedLists, []);

	requests[1].resolve({
		successful: true,
		code: 'release_candidates_available',
		data: {
			candidates: [
				{
					release_id: 8,
					tag: 'v1.1.0-alpha.1',
					version: '1.1.0-alpha.1',
					prerelease: true,
				},
			],
		},
	});
	await flush();

	assert.equal(harness.state().selectedRelease, null);
	assert.equal(presentedLists.length, 1);
	assert.equal(presentedLists[0].candidates[0].release_id, 8);
});

test('unsupported providers do not schedule discovery and supported providers recover once repository is found', () => {
	const repository = { value: 'workspace/package' };
	const form = {
		getAttribute: (name) =>
			name === 'data-ran-booster-repository-found' ? '1' : null,
		querySelector() {
			return repository;
		},
	};
	let supported = false;
	let forcedBranch = 0;
	let checks = 0;
	let timers = 0;
	const window = {
		clearTimeout() {},
		setTimeout() {
			timers += 1;
			return 1;
		},
	};
	const createHarness = Function(
		'form',
		'window',
		'setHidden',
		'candidates',
		'updateAdvancedSummary',
		'syncBranchCardMeta',
		'clearReleaseFieldError',
		'clearInstallErrorNotice',
		'isRepositoryFound',
		'hasSubdirectory',
		'forceBranchForSubdirectory',
		'providerSupported',
		'forceBranchForUnsupportedProvider',
		'showWaitingForRepository',
		'setChecking',
		'listCandidates',
		`"use strict";
		const observations = null, renderListingObservations = () => {};
		let requestSequence = 0;
		let installInFlight = false;
		let activeInspectBusy = null;
		let loadedCandidates = [];
		let loadedCandidatesKey = '';
		let loadedRepositoryKey = 'gh\\nRocketsAreNostalgic/example-plugin\\n';
		let userSelectedReleaseId = '';
		const releaseSelect = null;
		const currentRepositoryKey = () => 'gh\\nRocketsAreNostalgic/example-plugin\\n';
		${declaration('setReleaseSelectBusy')}
		let selectedRelease = { id: 7 };
		let releaseSelected = false;
		let discoveryTimer = null;
		${declaration('scheduleDiscovery')}
		return { scheduleDiscovery, state: () => ({ selectedRelease, releaseSelected }) };`
	);
	const harness = createHarness(
		form,
		window,
		(element, hidden) => {
			element.hidden = hidden;
		},
		{ hidden: false },
		() => {},
		() => {},
		() => {},
		() => {},
		() => true,
		() => false,
		() => {},
		() => supported,
		() => {
			forcedBranch += 1;
		},
		() => {},
		() => {
			checks += 1;
		},
		() => {}
	);

	harness.scheduleDiscovery();
	assert.equal(forcedBranch, 1);
	assert.equal(timers, 0);
	assert.equal(checks, 0);
	assert.equal(harness.state().selectedRelease, null);

	supported = true;
	harness.scheduleDiscovery({ autoSelect: true });
	assert.equal(timers, 1);
	assert.equal(checks, 1);
});

test('an unsupported provider forces an active release choice back to Branch', () => {
	let focused = 0;
	let clicked = 0;
	let unsupported = 0;
	const releaseChoice = {
		getAttribute(name) {
			return name === 'aria-pressed' ? 'true' : null;
		},
	};
	const branchChoice = {
		getAttribute: () => 'false',
		focus() {
			focused += 1;
		},
		click() {
			clicked += 1;
		},
	};
	const createHarness = Function(
		'releaseChoice',
		'branchChoice',
		'showUnsupportedProvider',
		`"use strict";
		let releaseSelected = true;
		let programmaticSourceSwitch = false;
		${declaration('selectSourceCard')}
		${declaration('forceBranchForUnsupportedProvider')}
		return forceBranchForUnsupportedProvider;`
	);
	const forceBranch = createHarness(releaseChoice, branchChoice, () => {
		unsupported += 1;
	});

	forceBranch();

	assert.equal(unsupported, 1);
	assert.equal(focused, 1);
	assert.equal(clicked, 1);
	assert.match(
		declaration('showUnsupportedProvider'),
		/selectedRelease = null;[\s\S]*releaseSelected = false;/
	);
	assert.match(
		declaration('showUnsupportedProvider'),
		/setHidden\(candidates, true\);/
	);
});

test('unsupported server responses use the provider state without retrying', () => {
	assert.match(
		declaration('showUnavailable'),
		/if \(code === 'unsupported_provider'\) \{\s*forceBranchForUnsupportedProvider\(false\);\s*return;/
	);
	assert.doesNotMatch(
		declaration('showUnsupportedProvider'),
		/retry:\s*true/
	);
	assert.match(
		declaration('listCandidates'),
		/if \(!providerSupported\(\)\) \{\s*forceBranchForUnsupportedProvider\(false\);\s*return;/
	);
});

test('the Add Releases failure adds the lookup-credential hint only for a retryable provider failure', () => {
	const hint = {
		text: 'A dedicated lookup credential helps avoid rate limits.',
		link: 'Choose a lookup credential',
		url: 'https://example.test/wp-admin/admin.php?page=ran-booster&tab=gh#ran-booster-public-lookup-profile-region',
	};
	const run = (code, lookupHint) => {
		const message = {
			children: [],
			append(...nodes) {
				this.children.push(...nodes);
			},
		};
		const factory = new Function(
			'env',
			`
			const { document, window, message, wp } = env;
			const noop = () => {};
			const forceBranchForUnsupportedProvider = noop, setChoiceState = noop, setHidden = noop;
			const setReleaseCardVisual = noop, setReleaseInstallBlocked = noop, selectSourceCard = noop;
			const syncSelectionBadges = noop;
			const config = { type: 'plugin' };
			const branchChoice = { getAttribute: () => 'false' };
			const includesPrereleases = () => false;
			const isConnecting = () => false;
			const staticDescription = 'Install from published releases.';
			const candidates = {}, releaseSelect = { replaceChildren: noop };
			let selectedRelease = null, userSelectedReleaseId = '', loadedCandidates = [], loadedCandidatesKey = '', loadedRepositoryKey = '', releaseSelected = true;
			const setStatus = noop;
			${declaration('setReleaseSelectBusy')}
			${topLevelDeclaration('providerFailureMessage')}
			${earlierDisclosureHelpers.slice(earlierDisclosureHelpers.indexOf('const appendLookupHint ='))}
			${declaration('showUnavailable')}
			return showUnavailable;
		`
		);
		factory({
			document: {
				createElement: (tag) => ({ tagName: tag }),
			},
			window: {
				location: {
					href: 'https://example.test/wp-admin/post.php',
					origin: 'https://example.test',
				},
			},
			message,
			wp: {
				i18n: {
					__: (text) => text,
					sprintf: (tpl, ...args) => {
						let i = 0;
						return tpl.replace(/%s/g, () =>
							String(args[i++] ?? '')
						);
					},
				},
			},
		})(code, lookupHint);
		return message.children;
	};

	const shown = run('unable_to_check', hint);
	assert.equal(shown[0], ` ${hint.text} `);
	assert.equal(shown[1].href, hint.url);
	assert.equal(shown[1].textContent, hint.link);
	assert.deepEqual(run('unable_to_check', null), []);
	assert.deepEqual(run('no_releases', hint), []);
	assert.deepEqual(run('release_invalid', hint), []);
	assert.deepEqual(
		run('unable_to_check', { ...hint, url: 'https://evil.test/' }),
		[]
	);
});

test('changing the Release select during an in-flight inspect discards the stale inspect response and restores busy state', async () => {
	assert.match(
		source,
		/releaseSelect\?\.addEventListener\('change', \(\) => \{\s*requestSequence \+= 1;\s*if \(installInFlight\) \{/
	);
	let pendingInspect = null;
	let restored = 0;
	let installed = 0;
	let errorsShown = 0;
	const createHarness = Function(
		'request',
		'setInstallSubmitBusy',
		'showReady',
		'installRelease',
		'showCandidateUnavailable',
		'clearReleaseFieldError',
		'clearInstallErrorNotice',
		'showInstallErrorNotice',
		'wp',
		`"use strict";
		let releaseSelected = true;
		let submittingProspectiveInstall = false;
		let installInFlight = false;
		let activeInspectBusy = null;
		let requestSequence = 0;
		let lastClickedInstallButton = null;
		const installActions = null;
		const isConnecting = () => false;
		const openConnectReleaseDialog = () => {};
		let selectedRelease = { id: 'r1', tag: 'v1.0.0', version: '1.0.0', channel: 'stable' };
		${declaration('inspectAndInstallRelease')}
		return {
			inspectAndInstallRelease,
			changeSelect(nextRelease) {
				requestSequence += 1;
				if (installInFlight) {
					activeInspectBusy?.restore();
					activeInspectBusy = null;
					installInFlight = false;
				}
				selectedRelease = nextRelease;
			},
			state: () => ({ installInFlight, requestSequence }),
		};`
	);
	const harness = createHarness(
		() => {
			pendingInspect = deferred();
			return pendingInspect.promise;
		},
		() => ({
			updateLabel() {},
			restore() {
				restored += 1;
			},
		}),
		() => true,
		() => {
			installed += 1;
		},
		() => {
			errorsShown += 1;
		},
		() => {},
		() => {},
		() => {
			errorsShown += 1;
		},
		{ i18n: { __: (text) => text } }
	);

	const submitPromise = harness.inspectAndInstallRelease({
		preventDefault() {},
	});
	assert.equal(harness.state().installInFlight, true);

	harness.changeSelect({
		id: 'r2',
		tag: 'v0.9.0',
		version: '0.9.0',
		channel: 'stable',
	});
	assert.equal(harness.state().installInFlight, false);
	assert.equal(restored, 1);

	pendingInspect.resolve({
		successful: true,
		code: 'release_ready',
		data: {
			release_id: 'r1',
			tag: 'v1.0.0',
			fingerprint: 'v2:' + 'a'.repeat(64),
			install_nonce: 'stale-nonce',
		},
	});
	await submitPromise;

	assert.equal(installed, 0);
	assert.equal(errorsShown, 0);
	assert.equal(restored, 1);
});

test('the inspection nonce travels to final form submission', () => {
	const fields = new Map();
	let submissions = 0;
	const form = {
		elements: {
			namedItem(name) {
				if (!fields.has(name)) {
					fields.set(name, { value: '', disabled: false });
				}
				return fields.get(name);
			},
		},
		getAttribute: () => '/create',
		setAttribute() {},
		addEventListener() {},
		requestSubmit() {
			submissions += 1;
		},
	};
	const createHarness = new Function(
		'env',
		`
		const { form, config, wp } = env;
		const install = {};
		let submittingProspectiveInstall = false;
		const releaseChannel = () => 'stable';
		const validFingerprint = value => /^v2:[a-f0-9]{64}$/.test(value);
		const showInstallErrorNotice = () => { throw new Error('Unexpected install error'); };
		let selectedRelease = { id: '42', tag: 'v1.0.0', channel: 'stable' };
		${declaration('showReady')}
		${declaration('installRelease')}
		return { showReady, installRelease };
	`
	);
	const harness = createHarness({
		form,
		config: { type: 'plugin', adminPostUrl: '/apply' },
		wp: { i18n: { __: (text) => text, sprintf: (text) => text } },
	});
	harness.showReady({
		release_id: '42',
		tag: 'v1.0.0',
		version: '1.0.0',
		fingerprint: `v2:${'a'.repeat(64)}`,
		install_nonce: 'review-bound-nonce',
	});
	harness.installRelease({ preventDefault() {} }, true);
	assert.equal(
		fields.get('ran_booster_release_install_nonce').value,
		'review-bound-nonce'
	);
	assert.equal(fields.get('ran_booster_release_install_another').value, '1');
	assert.equal(fields.has('provider_expectation'), false);
	assert.equal(submissions, 1);
});

test('a stale in-flight check-at-Install inspection cannot restore install authority after source change', async () => {
	const pending = deferred();
	let ready = 0;
	let installed = 0;
	let restored = 0;
	const createHarness = new Function(
		'request',
		'showReady',
		'installRelease',
		'onRestore',
		`
		let selectedRelease = { id: '42', tag: 'v1.0.0' };
		let userSelectedReleaseId = '';
		let loadedCandidates = [];
		let loadedCandidatesKey = '';
		let loadedRepositoryKey = '';
		let releaseSelected = true;
		const releaseSelect = null;
		const currentRepositoryKey = () => 'gh\\n\\n';
		${declaration('setReleaseSelectBusy')}
		let installInFlight = false;
		let submittingProspectiveInstall = false;
		let lastClickedInstallButton = null;
		const observations = null, renderListingObservations = () => {};
		let requestSequence = 0, discoveryTimer = null;
		const installActions = { querySelector: () => null };
		const candidates = { hidden: true };
		const window = { clearTimeout() {} };
		const form = { querySelector: () => ({ value: '' }), getAttribute: () => '0' };
		const wp = { i18n: { __: (text) => text } };
		const setChecking = () => {}, showCandidateUnavailable = () => {}, setHidden = () => {};
		const clearReleaseFieldError = () => {}, clearInstallErrorNotice = () => {};
		const showInstallErrorNotice = () => {}, syncBranchCardMeta = () => {};
		const setInstallSubmitBusy = () => ({ updateLabel() {}, restore: onRestore });
		const isConnecting = () => false;
		const openConnectReleaseDialog = () => {};
		const updateAdvancedSummary = () => {}, isRepositoryFound = () => false, hasSubdirectory = () => false, providerSupported = () => true;
		const forceBranchForSubdirectory = () => {}, forceBranchForUnsupportedProvider = () => {}, showWaitingForRepository = () => {};
		${declaration('inspectAndInstallRelease')}
		${declaration('scheduleDiscovery')}
		return { inspectAndInstallRelease, scheduleDiscovery, selected: () => selectedRelease };
	`
	);
	const harness = createHarness(
		() => pending.promise,
		() => {
			ready += 1;
			return true;
		},
		() => {
			installed += 1;
		},
		() => {
			restored += 1;
		}
	);
	const inspection = harness.inspectAndInstallRelease({
		preventDefault() {},
	});
	harness.scheduleDiscovery();
	pending.resolve({
		successful: true,
		code: 'release_ready',
		data: {
			install_nonce: 'old-review-nonce',
		},
	});
	await inspection;
	assert.equal(ready, 0);
	assert.equal(installed, 0);
	assert.equal(restored, 1);
	assert.equal(harness.selected(), null);
});

test('managed release failures show the static warning Notice without a redraw event', () => {
	const errorMessage = { textContent: '' };
	const errorNotice = { hidden: true };
	const showError = Function(
		'errorMessage',
		'errorNotice',
		`const appendLookupHint = () => {}; ${declaration('showError')} return showError;`
	)(errorMessage, errorNotice);
	// The PHP-rendered Notice has no dispatchEvent here: calling one throws.
	showError('Could not load releases.');
	assert.equal(errorMessage.textContent, 'Could not load releases.');
	assert.equal(errorNotice.hidden, false);
});

for (const enhanced of [true, false]) {
	test(`managed candidate refresh uses ${enhanced ? 'HTMX swap' : 'native removal'}`, async () => {
		const order = [];
		const candidateList = {
			replaceChildren: () => order.push('native-clear'),
		};
		const window = { CustomEvent: class {} };
		if (enhanced) {
			window.htmx = {
				swap: (target, html, spec) => {
					assert.equal(target, candidateList);
					assert.equal(html, '');
					assert.equal(spec.swapStyle, 'innerHTML');
					assert.equal(spec.swapDelay, 0);
					assert.equal(spec.settleDelay, 0);
					order.push('htmx-swap');
				},
			};
		}
		const review = { hidden: false };
		const reviewCalls = [];
		const list = Function(
			'candidateList',
			'review',
			'syncReviewButton',
			'window',
			'wp',
			'request',
			`let sequence = 0, selected = null; const branch = false; const clearChosen=()=>{}, clearError=()=>{}, setListBusy=()=>{}, setStatus=()=>{}, showError=()=>{}, showPlaceholder=()=>{}; const candidates=null, observations=null; const renderListingObservations=()=>{}; const __ = wp.i18n.__; ${declaration('list')} return list;`
		)(
			candidateList,
			review,
			(state) => reviewCalls.push(state),
			window,
			{ i18n: { __: (text) => text } },
			async () => ({ successful: false })
		);
		await list();
		assert.equal(reviewCalls.at(-1)?.enabled, false);
		assert.deepEqual(order, [enhanced ? 'htmx-swap' : 'native-clear']);
	});
}

const eligibleMessage = 'Switch to releases using the %s track.';
const notReadyMessage =
	'Releases aren’t ready. Fix the readiness checks below.';

function switchBarHarness({ ready, track = 'Stable', disabled = false }) {
	const attributes = new Map();
	const wrapperAttributes = new Map([
		...(ready ? [] : [['data-ran-booster-reason-tooltip', '']]),
	]);
	const reason = { id: 'reason-id', hidden: !ready };
	const wrapper = {
		removeAttribute: (name) => wrapperAttributes.delete(name),
		setAttribute: (name, value) => wrapperAttributes.set(name, value),
		querySelector: () => reason,
	};
	const button = {
		disabled,
		dataset: { ranBoosterUseReleasesReady: ready ? 'true' : 'false' },
		closest: () => wrapper,
		getAttribute: (name) => attributes.get(name) ?? null,
		setAttribute: (name, value) => attributes.set(name, value),
		removeAttribute: (name) => attributes.delete(name),
	};
	const summary = {
		textContent: '',
		dataset: {
			ranBoosterUseReleasesSummary: eligibleMessage,
			ranBoosterUseReleasesSummaryUnavailable: notReadyMessage,
		},
	};
	const badge = { textContent: track };
	const document = {
		querySelector: (selector) =>
			({
				'[data-ran-booster-use-releases]': button,
				'[data-ran-booster-use-releases-summary]': summary,
				'[data-ran-booster-release-track-summary]': badge,
			})[selector] ?? null,
	};
	const sync = new Function(
		'document',
		`${declaration('syncUseReleasesState')}\nreturn syncUseReleasesState;`
	)(document);
	return {
		sync,
		button,
		summary,
		badge,
		attributes,
		wrapperAttributes,
		reason,
	};
}

test('Use releases clears its tooltip and aria-disabled when readiness is true', () => {
	const bar = switchBarHarness({ ready: true, track: 'Preview' });
	bar.sync();
	assert.equal(bar.attributes.get('aria-disabled'), 'false');
	assert.equal(
		bar.wrapperAttributes.has('data-ran-booster-reason-tooltip'),
		false
	);
});

test('Use releases re-applies aria-disabled and tooltip when readiness is lost', () => {
	const bar = switchBarHarness({ ready: true });
	bar.sync();
	bar.button.dataset.ranBoosterUseReleasesReady = 'false';
	bar.sync();
	assert.equal(bar.attributes.get('aria-disabled'), 'true');
	assert.equal(bar.attributes.get('aria-describedby'), 'reason-id');
	assert.equal(
		bar.wrapperAttributes.has('data-ran-booster-reason-tooltip'),
		true
	);
});

test('Use releases restores enabled state and hides reason when readiness is gained', () => {
	const bar = switchBarHarness({ ready: false });
	bar.sync();
	assert.equal(bar.attributes.get('aria-disabled'), 'true');
	bar.button.dataset.ranBoosterUseReleasesReady = 'true';
	bar.sync();
	assert.equal(bar.attributes.get('aria-disabled'), 'false');
	assert.equal(bar.attributes.has('aria-describedby'), false);
	assert.equal(bar.reason.hidden, true);
});

test('the release track disclosure badge follows the selected release track switch', () => {
	const bar = switchBarHarness({ ready: true });
	bar.badge.dataset = {
		ranBoosterTrackStableLabel: 'Stable track',
		ranBoosterTrackPreviewLabel: 'Preview track',
		ranBoosterTrackStableShort: 'Stable',
		ranBoosterTrackPreviewShort: 'Preview',
		ranBoosterTrackShort: 'Stable',
	};
	const target = {
		type: 'checkbox',
		checked: true,
		value: 'prerelease',
		matches: () => true,
		closest: () => ({ querySelector: () => bar.badge }),
	};
	new Function(
		'document',
		'event',
		`${declaration('syncUseReleasesState')}\n${declaration('updateReleaseTrackSummary')}\nupdateReleaseTrackSummary(event);`
	)(
		{
			querySelector: (selector) =>
				({
					'[data-ran-booster-use-releases]': bar.button,
					'[data-ran-booster-release-track-summary]': bar.badge,
				})[selector] ?? null,
		},
		{ target }
	);
	assert.equal(bar.badge.textContent, 'Preview track');
});

test('the script watches the ready flag so readiness changes reach the switch bar', () => {
	assert.match(
		source,
		/attributeFilter: \['data-ran-booster-use-releases-ready'\]/
	);
});

test('installRelease removes hx-post when absent and restores state if htmx:beforeRequest cancels', () => {
	for (const scenario of ['null-after-request', 'cancelled', 'aborted']) {
		const attrs = new Map(
			scenario === 'null-after-request'
				? []
				: [['hx-post', '/wp-admin/admin.php?page=ran-booster-create']]
		);
		const formListeners = new Map();
		const docListeners = new Map();
		const hiddenInputs = new Map(
			[
				'release_id',
				'release_tag',
				'release_fingerprint',
				'ran_booster_release_install_nonce',
				'release_channel',
			].map((name) => [name, { value: '' }])
		);
		const branchAction = { disabled: false };
		hiddenInputs.set('ran_booster[action]', branchAction);

		const form = {
			elements: {
				namedItem: (name) => hiddenInputs.get(name) ?? null,
			},
			getAttribute: (name) => attrs.get(name) ?? null,
			setAttribute: (name, value) => attrs.set(name, String(value)),
			removeAttribute: (name) => attrs.delete(name),
			addEventListener: (type, fn) => formListeners.set(type, fn),
			removeEventListener: (type, fn) => {
				if (formListeners.get(type) === fn) {
					formListeners.delete(type);
				}
			},
			requestSubmit() {
				assert.equal(
					attrs.get('hx-post'),
					'/wp-admin/admin-post.php',
					scenario
				);
				assert.equal(branchAction.disabled, true, scenario);
				if (scenario === 'cancelled') {
					docListeners.get('htmx:beforeRequest')?.({
						target: form,
						defaultPrevented: true,
					});
				} else if (scenario === 'aborted') {
					formListeners.get('htmx:sendAbort')?.();
				} else {
					formListeners.get('htmx:afterRequest')?.();
				}
			},
		};
		const doc = {
			addEventListener: (type, fn) => docListeners.set(type, fn),
			removeEventListener: (type, fn) => {
				if (docListeners.get(type) === fn) {
					docListeners.delete(type);
				}
			},
		};
		const installRelease = Function(
			'document',
			'form',
			'install',
			'config',
			'selectedRelease',
			'validFingerprint',
			'showUnavailable',
			`${declaration('installRelease')}\nreturn installRelease;`
		)(
			doc,
			form,
			{ type: 'submit' },
			{ adminPostUrl: '/wp-admin/admin-post.php' },
			{
				id: '42',
				tag: 'v1.0.0',
				fingerprint: 'v2:' + 'a'.repeat(64),
				installNonce: 'nonce-123',
				channel: 'stable',
			},
			() => true,
			() => assert.fail('Should not mark unavailable')
		);

		installRelease({ preventDefault() {} });
		assert.equal(branchAction.disabled, false, scenario);
		assert.equal(
			attrs.get('hx-post') ?? null,
			scenario === 'null-after-request'
				? null
				: '/wp-admin/admin.php?page=ran-booster-create',
			scenario
		);
		assert.equal(formListeners.size, 0, scenario);
		assert.equal(docListeners.size, 0, scenario);
	}
});

test('create-page release workflow re-initializes on wpbody-content HTMX swaps and cleans up detached listeners', () => {
	assert.match(
		source,
		/if \(event\.detail\?\.target\?\.id === 'wpbody-content'\) \{\s*initializeCreateReleaseWorkflow\(\);/
	);
	assert.match(source, /function initializeCreateReleaseWorkflow\(\) \{/);
	assert.match(source, /if \(createReleaseForms\.has\(form\)\)/);
	assert.match(source, /if \(form\.isConnected === false\)/);
	assert.match(source, /activeCreateReleaseCleanup\?\.\(\)/);
	assert.match(
		declaration('cleanupCreateWorkflow'),
		/requestSequence \+= 1;/
	);
});

test('managed release browser populates go-back confirmation version on Automatic and Manual, shows inline choose hint only on Manual, and omits both on Disabled', async () => {
	const runCase = async (policy) => {
		const goBackNode = { textContent: '', hidden: true };
		const trackForm = {
			dataset: {
				ranBoosterReleaseChannelPolicy: policy,
			},
			querySelector: (selector) =>
				selector === '[data-ran-booster-release-track-go-back]'
					? goBackNode
					: null,
		};
		const list = Function(
			'document',
			'wp',
			'window',
			'host',
			'branch',
			'canInspect',
			'candidateList',
			'candidates',
			'review',
			'managedBrowser',
			'showPlaceholder',
			'setStatus',
			'clearChosen',
			'clearError',
			'setListBusy',
			'showError',
			'promptReview',
			'mountDisclosure',
			'renderListingObservations',
			'observations',
			'request',
			'__',
			'sprintf',
			`
			let sequence = 0;
			let selected = null;
			const syncReviewButton = () => {};
			const createElement = () => ({
				className: '',
				dataset: {},
				textContent: '',
				hidden: false,
				children: [],
				setAttribute() {},
				addEventListener() {},
				append(...nodes) { this.children.push(...nodes); },
			});
			document.createElement = createElement;
			${declaration('list')}
			return list;
			`
		)(
			{ querySelector: () => trackForm },
			observationI18n,
			{},
			{ querySelector: () => trackForm },
			false,
			() => false,
			{ replaceChildren() {}, append() {} },
			{ hidden: true },
			null,
			{ dataset: { ranBoosterManagedReleaseOlder: 'false' } },
			() => {},
			() => {},
			() => {},
			() => {},
			() => {},
			() => {},
			() => {},
			() => {},
			() => {},
			observationNode(),
			async () => ({
				successful: true,
				code: 'release_candidates_available',
				data: {
					candidates: [
						{
							release_id: 1,
							version: 'v0.3.0',
							tag: 'v0.3.0',
							prerelease: false,
							version_relationship: 'older',
							latest_eligible: true,
						},
					],
				},
			}),
			observationI18n.i18n.__,
			(format, ...args) =>
				format.replace(/%s/g, () => String(args.shift() ?? ''))
		);

		await list();

		return {
			confirmVersion: trackForm.dataset.ranBoosterGoBackVersion ?? '',
			inlineHidden: goBackNode.hidden,
			inlineText: goBackNode.textContent,
		};
	};

	assert.deepEqual(await runCase('automatic'), {
		confirmVersion: '0.3.0',
		inlineHidden: true,
		inlineText: '',
	});
	assert.deepEqual(await runCase('manual'), {
		confirmVersion: '0.3.0',
		inlineHidden: false,
		inlineText: 'To go back sooner, choose v0.3.0 below.',
	});
	assert.deepEqual(await runCase('disabled'), {
		confirmVersion: '',
		inlineHidden: true,
		inlineText: '',
	});
});

function createInPlaceRefreshHarness() {
	let channel = 'stable';
	let repo = 'RocketsAreNostalgic/example-plugin';
	const pending = [];
	const statusCalls = [];
	const selectAttrs = new Map([
		['aria-describedby', 'ran-booster-release-select-help-plugin'],
	]);
	let selectFocusCalls = 0;
	const toggle = {
		id: 'ran-booster-release-channel-plugin',
		focused: true,
	};
	const doc = {
		activeElement: toggle,
		createElement(tagName) {
			return {
				tagName,
				value: '',
				textContent: '',
				className: '',
				attributes: new Map(),
				setAttribute(name, value) {
					this.attributes.set(name, String(value));
				},
			};
		},
	};
	const releaseSelect = {
		disabled: false,
		value: '',
		children: [],
		append(...nodes) {
			this.children.push(...nodes);
		},
		replaceChildren(...nodes) {
			this.children = [...nodes];
		},
		getAttribute(name) {
			return selectAttrs.get(name) ?? null;
		},
		setAttribute(name, value) {
			selectAttrs.set(name, String(value));
		},
		removeAttribute(name) {
			selectAttrs.delete(name);
		},
		focus() {
			selectFocusCalls += 1;
			doc.activeElement = releaseSelect;
		},
	};
	const candidates = { hidden: true };
	const releaseFieldError = {
		id: 'ran-booster-release-select-error-plugin',
		hidden: true,
	};
	const releaseFieldErrorText = { textContent: '' };
	const releaseFieldActions = { hidden: true };
	const form = {
		getAttribute(name) {
			return name === 'data-ran-booster-repository-found' ? '1' : null;
		},
		querySelector(selector) {
			if (selector === '[name="ran_booster[repository]"]') {
				return { value: repo };
			}
			if (selector === '.ran-booster-provider-input') {
				return { value: 'gh' };
			}
			if (selector === '.ran-booster-credential-input') {
				return { value: '' };
			}
			return null;
		},
	};
	const window = {
		clearTimeout() {},
		setTimeout(callback) {
			callback();
			return 1;
		},
	};
	const wp = {
		i18n: {
			__: (text) => text,
			_n: (singular, plural, count) => (count === 1 ? singular : plural),
			sprintf: (template, ...values) => {
				let i = 0;
				return template.replace(/%(?:(\d+)\$)?[ds]/g, (_, idx) =>
					String(
						idx !== undefined
							? values[Number(idx) - 1]
							: values[i++]
					)
				);
			},
		},
	};
	const request = () => {
		const next = deferred();
		pending.push(next);
		return next.promise;
	};
	const harness = Function(
		'document',
		'window',
		'wp',
		'form',
		'candidates',
		'releaseSelect',
		'releaseFieldError',
		'releaseFieldErrorText',
		'releaseFieldActions',
		'request',
		'getChannel',
		'onStatus',
		`"use strict";
		const config = { type: 'plugin' };
		const staticDescription = 'Install from published releases.';
		const branchChoice = { getAttribute: () => 'false' };
		const message = { append() {} };
		let requestSequence = 0;
		let selectedRelease = null;
		let userSelectedReleaseId = '';
		let loadedCandidates = [];
		let loadedCandidatesKey = '';
		let loadedRepositoryKey = '';
		let releaseSelected = true;
		let userSelectedSource = false;
		let programmaticSourceSwitch = false;
		let installInFlight = false;
		let activeInspectBusy = null;
		let discoveryTimer = null;
		const releaseChannel = () => getChannel();
		const includesPrereleases = () => releaseChannel() === 'prerelease';
		const selectedProvider = () => form.querySelector('.ran-booster-provider-input')?.value || '';
		const providerSupported = () => true;
		const isRepositoryFound = () => form.getAttribute('data-ran-booster-repository-found') === '1';
		const hasSubdirectory = () => false;
		const setHidden = (el, hidden) => { if (el) { el.hidden = hidden; } };
		const setChoiceState = () => {};
		const setReleaseCardVisual = () => {};
		const setReleaseInstallBlocked = () => {};
		const selectSourceCard = () => {};
		const syncSelectionBadges = () => {};
		const syncBranchCardMeta = () => {};
		const updateAdvancedSummary = () => {};
		const emitInstallSummarySync = () => {};
		const clearInstallErrorNotice = () => {};
		const forceBranchForSubdirectory = () => {};
		const forceBranchForUnsupportedProvider = () => {};
		const showWaitingForRepository = () => {
			selectedRelease = null;
			userSelectedReleaseId = '';
			loadedCandidates = [];
			loadedCandidatesKey = '';
			loadedRepositoryKey = '';
			setReleaseSelectBusy(false);
			setHidden(candidates, true);
		};
		const setChecking = () => {};
		const setStatus = (title, description, opts) => {
			onStatus({ title, description, opts });
		};
		const appendLookupHint = () => {};
		const rateLimitMessage = () => 'Rate limited.';
		${topLevelDeclaration('providerFailureMessage')}
		${declaration('currentRepositoryKey')}
		${declaration('currentCandidatesKey')}
		${declaration('setReleaseSelectBusy')}
		${declaration('clearReleaseFieldError')}
		${declaration('releaseCardSubtitle')}
		${declaration('formatCandidateOptionLabel')}
		${declaration('showUnavailable')}
		${declaration('showCandidates')}
		${declaration('listCandidates')}
		${declaration('chooseBranch')}
		${declaration('scheduleDiscovery')}
		return {
			scheduleDiscovery,
			listCandidates,
			chooseBranch,
			selectRelease(id) {
				releaseSelect.value = String(id);
				const chosen =
					loadedCandidates.find((c) => String(c.release_id) === String(id)) ||
					null;
				selectedRelease = chosen
					? {
							id: chosen.release_id,
							tag: chosen.tag,
							version: chosen.version,
							channel: releaseChannel(),
						}
					: null;
				userSelectedReleaseId = chosen ? String(chosen.release_id) : '';
			},
			state: () => ({
				selectedRelease,
				userSelectedReleaseId,
				loadedRepositoryKey,
			}),
		};`
	)(
		doc,
		window,
		wp,
		form,
		candidates,
		releaseSelect,
		releaseFieldError,
		releaseFieldErrorText,
		releaseFieldActions,
		request,
		() => channel,
		(entry) => statusCalls.push(entry)
	);

	return {
		harness,
		doc,
		toggle,
		candidates,
		releaseSelect,
		selectAttrs,
		releaseFieldError,
		releaseFieldErrorText,
		releaseFieldActions,
		pending,
		statusCalls,
		selectFocusCalls: () => selectFocusCalls,
		setChannel(next) {
			channel = next;
		},
		setRepo(next) {
			repo = next;
		},
	};
}

test('toggling Include preview releases refreshes the Install Release select in place without hiding it, stealing focus, or losing explicit choice', async () => {
	const env = createInPlaceRefreshHarness();

	// Initial repository discovery loads stable releases.
	env.harness.scheduleDiscovery({ autoSelect: true });
	assert.equal(env.candidates.hidden, true);
	env.pending[0].resolve({
		successful: true,
		code: 'release_candidates_available',
		data: {
			candidates: [
				{
					release_id: 'r2',
					tag: 'v1.0.0',
					version: '1.0.0',
					prerelease: false,
				},
				{
					release_id: 'r3',
					tag: 'v0.9.0',
					version: '0.9.0',
					prerelease: false,
				},
			],
		},
	});
	await flush();

	assert.equal(env.candidates.hidden, false);
	assert.equal(env.releaseSelect.disabled, false);
	assert.equal(env.selectAttrs.get('aria-busy') ?? null, null);
	assert.equal(env.releaseSelect.value, 'r2');

	// Simulate a stale check-failure validity error on the select before toggling.
	env.selectAttrs.set('aria-invalid', 'true');
	env.selectAttrs.set(
		'aria-describedby',
		'ran-booster-release-select-error-plugin ran-booster-release-select-help-plugin'
	);
	env.releaseFieldError.hidden = false;
	env.releaseFieldErrorText.textContent = 'Check failed.';
	env.releaseFieldActions.hidden = false;

	// Toggle Include preview releases ON while focus rests on the toggle.
	env.doc.activeElement = env.toggle;
	env.setChannel('prerelease');
	env.harness.scheduleDiscovery({ autoSelect: false });

	// In-flight state: select stays visible with existing options, disabled + aria-busy, stale error cleared, focus untouched.
	assert.equal(env.candidates.hidden, false);
	assert.equal(env.releaseSelect.children.length, 2);
	assert.equal(env.releaseSelect.disabled, true);
	assert.equal(env.selectAttrs.get('aria-busy'), 'true');
	assert.equal(env.selectAttrs.get('aria-invalid') ?? null, null);
	assert.equal(env.releaseFieldError.hidden, true);
	assert.equal(env.doc.activeElement, env.toggle);
	assert.equal(env.selectFocusCalls(), 0);

	// Resolve with a newer preview release added.
	env.pending[1].resolve({
		successful: true,
		code: 'release_candidates_available',
		data: {
			candidates: [
				{
					release_id: 'r1',
					tag: 'v1.1.0-beta.1',
					version: '1.1.0-beta.1',
					prerelease: true,
				},
				{
					release_id: 'r2',
					tag: 'v1.0.0',
					version: '1.0.0',
					prerelease: false,
				},
				{
					release_id: 'r3',
					tag: 'v0.9.0',
					version: '0.9.0',
					prerelease: false,
				},
			],
		},
	});
	await flush();

	assert.equal(env.candidates.hidden, false);
	assert.equal(env.releaseSelect.disabled, false);
	assert.equal(env.selectAttrs.get('aria-busy') ?? null, null);
	assert.equal(env.releaseSelect.children.length, 3);
	assert.equal(env.releaseSelect.value, 'r1');
	assert.equal(env.harness.state().selectedRelease.id, 'r1');
	assert.equal(env.doc.activeElement, env.toggle);
	assert.equal(env.selectFocusCalls(), 0);
	assert.equal(
		env.statusCalls.at(-1).description,
		'3 eligible releases available.'
	);
	assert.deepEqual(env.statusCalls.at(-1).opts, {
		screenReaderOnly: true,
		hidden: false,
	});

	// Explicit user selection is preserved across an in-place refresh when still present.
	env.harness.selectRelease('r3');
	env.setChannel('stable');
	env.harness.scheduleDiscovery({ autoSelect: false });
	assert.equal(env.candidates.hidden, false);
	assert.equal(env.releaseSelect.disabled, true);
	assert.equal(env.selectAttrs.get('aria-busy'), 'true');

	env.pending[2].resolve({
		successful: true,
		code: 'release_candidates_available',
		data: {
			candidates: [
				{
					release_id: 'r2',
					tag: 'v1.0.0',
					version: '1.0.0',
					prerelease: false,
				},
				{
					release_id: 'r3',
					tag: 'v0.9.0',
					version: '0.9.0',
					prerelease: false,
				},
			],
		},
	});
	await flush();

	assert.equal(env.releaseSelect.disabled, false);
	assert.equal(env.selectAttrs.get('aria-busy') ?? null, null);
	assert.equal(env.releaseSelect.value, 'r3');
	assert.equal(env.harness.state().selectedRelease.id, 'r3');

	// Switching to a brand-new repository still hides candidates until the new repo loads.
	env.setRepo('RocketsAreNostalgic/another-plugin');
	env.harness.scheduleDiscovery({ autoSelect: false });
	assert.equal(env.candidates.hidden, true);
	assert.equal(env.releaseSelect.disabled, false);
	assert.equal(env.selectAttrs.get('aria-busy') ?? null, null);
});

test('in-place Release select refresh never leaves the select stuck disabled on failure, empty results, rapid toggles, or Branch switch', async () => {
	// Case 1: failed refresh (unable_to_check) restores disabled=false and clears aria-busy.
	{
		const env = createInPlaceRefreshHarness();
		env.harness.scheduleDiscovery({ autoSelect: true });
		env.pending[0].resolve({
			successful: true,
			code: 'release_candidates_available',
			data: {
				candidates: [
					{
						release_id: 'r1',
						tag: 'v1.0.0',
						version: '1.0.0',
						prerelease: false,
					},
				],
			},
		});
		await flush();

		env.setChannel('prerelease');
		env.harness.scheduleDiscovery({ autoSelect: false });
		assert.equal(env.releaseSelect.disabled, true);
		assert.equal(env.selectAttrs.get('aria-busy'), 'true');

		env.pending[1].resolve({
			successful: false,
			code: 'unable_to_check',
			data: {},
		});
		await flush();

		assert.equal(env.releaseSelect.disabled, false);
		assert.equal(env.selectAttrs.get('aria-busy') ?? null, null);
		assert.equal(env.candidates.hidden, true);
	}

	// Case 2: 0 releases (no_releases) restores disabled=false and clears aria-busy.
	{
		const env = createInPlaceRefreshHarness();
		env.harness.scheduleDiscovery({ autoSelect: true });
		env.pending[0].resolve({
			successful: true,
			code: 'release_candidates_available',
			data: {
				candidates: [
					{
						release_id: 'r1',
						tag: 'v1.0.0-beta.1',
						version: '1.0.0-beta.1',
						prerelease: true,
					},
				],
			},
		});
		await flush();

		env.setChannel('stable');
		env.harness.scheduleDiscovery({ autoSelect: false });
		assert.equal(env.releaseSelect.disabled, true);
		assert.equal(env.selectAttrs.get('aria-busy'), 'true');

		env.pending[1].resolve({
			successful: true,
			code: 'release_candidates_available',
			data: { candidates: [] },
		});
		await flush();

		assert.equal(env.releaseSelect.disabled, false);
		assert.equal(env.selectAttrs.get('aria-busy') ?? null, null);
		assert.equal(env.candidates.hidden, true);
	}

	// Case 3: rapid double toggle ignores stale response and unlocks only when the latest completes.
	{
		const env = createInPlaceRefreshHarness();
		env.harness.scheduleDiscovery({ autoSelect: true });
		env.pending[0].resolve({
			successful: true,
			code: 'release_candidates_available',
			data: {
				candidates: [
					{
						release_id: 'r1',
						tag: 'v1.0.0',
						version: '1.0.0',
						prerelease: false,
					},
				],
			},
		});
		await flush();

		env.setChannel('prerelease');
		env.harness.scheduleDiscovery({ autoSelect: false });
		env.setChannel('stable');
		env.harness.scheduleDiscovery({ autoSelect: false });

		assert.equal(env.candidates.hidden, false);
		assert.equal(env.releaseSelect.disabled, true);
		assert.equal(env.selectAttrs.get('aria-busy'), 'true');

		// Stale first toggle finishes late: select stays busy until the second finishes.
		env.pending[1].resolve({
			successful: true,
			code: 'release_candidates_available',
			data: {
				candidates: [
					{
						release_id: 'r2',
						tag: 'v1.1.0-beta.1',
						version: '1.1.0-beta.1',
						prerelease: true,
					},
				],
			},
		});
		await flush();
		assert.equal(env.releaseSelect.disabled, true);
		assert.equal(env.selectAttrs.get('aria-busy'), 'true');

		env.pending[2].resolve({
			successful: true,
			code: 'release_candidates_available',
			data: {
				candidates: [
					{
						release_id: 'r1',
						tag: 'v1.0.0',
						version: '1.0.0',
						prerelease: false,
					},
				],
			},
		});
		await flush();
		assert.equal(env.releaseSelect.disabled, false);
		assert.equal(env.selectAttrs.get('aria-busy') ?? null, null);
		assert.equal(env.releaseSelect.value, 'r1');
	}

	// Case 4: switching to Branch mid-refresh restores disabled=false and clears aria-busy.
	{
		const env = createInPlaceRefreshHarness();
		env.harness.scheduleDiscovery({ autoSelect: true });
		env.pending[0].resolve({
			successful: true,
			code: 'release_candidates_available',
			data: {
				candidates: [
					{
						release_id: 'r1',
						tag: 'v1.0.0',
						version: '1.0.0',
						prerelease: false,
					},
				],
			},
		});
		await flush();

		env.setChannel('prerelease');
		env.harness.scheduleDiscovery({ autoSelect: false });
		assert.equal(env.releaseSelect.disabled, true);
		assert.equal(env.selectAttrs.get('aria-busy'), 'true');

		env.harness.chooseBranch();
		assert.equal(env.releaseSelect.disabled, false);
		assert.equal(env.selectAttrs.get('aria-busy') ?? null, null);
	}
});

test('syncPreviewToggleBadge updates the sibling On/Off status pill for Install toggles via ranBoosterBadge and fallback', () => {
	const helperStart = source.indexOf('const syncPreviewToggleBadge = ');
	assert.notEqual(helperStart, -1);
	let depth = 0;
	let helperEnd = -1;
	for (
		let index = source.indexOf('{', helperStart);
		index < source.length;
		index++
	) {
		if (source[index] === '{') {
			depth += 1;
		} else if (source[index] === '}') {
			depth -= 1;
			if (depth === 0) {
				helperEnd = source.indexOf(';', index) + 1;
				break;
			}
		}
	}
	assert.notEqual(helperEnd, -1);
	const helperSource = source.slice(helperStart, helperEnd);

	const makeRow = () => {
		const attrs = new Map([['data-ran-booster-badge-intent', 'none']]);
		const badge = {
			className:
				'ran-wp-ui-text is-body-sm ran-wp-ui-badge is-none-intent',
			textContent: 'Off',
			setAttribute(name, value) {
				attrs.set(name, String(value));
			},
			getAttribute(name) {
				return attrs.get(name) ?? null;
			},
		};
		const input = {
			closest(selector) {
				if (selector === '.ran-booster-settings__switch-row') {
					return {
						querySelector(childSelector) {
							return childSelector ===
								'[data-ran-booster-toggle-status]'
								? badge
								: null;
						},
					};
				}
				return null;
			},
		};
		return { input, badge };
	};

	// With window.ranBoosterBadge.update present.
	const helperCalls = [];
	const withHelper = Function(
		'window',
		'wp',
		`"use strict"; ${helperSource} return syncPreviewToggleBadge;`
	)(
		{
			ranBoosterBadge: {
				update(badge, label, intent) {
					helperCalls.push({ badge, label, intent });
					badge.className = `ran-wp-ui-text is-body-sm ran-wp-ui-badge is-${intent}-intent`;
					badge.setAttribute('data-ran-booster-badge-intent', intent);
					badge.textContent = label;
				},
			},
		},
		observationI18n
	);
	const rowA = makeRow();
	withHelper(rowA.input, true);
	assert.equal(rowA.badge.textContent, 'On');
	assert.equal(
		rowA.badge.getAttribute('data-ran-booster-badge-intent'),
		'stable'
	);
	assert.equal(helperCalls.length, 1);

	withHelper(rowA.input, true, true);
	assert.equal(rowA.badge.textContent, 'Saving…');
	assert.equal(
		rowA.badge.getAttribute('data-ran-booster-badge-intent'),
		'informational'
	);

	withHelper(rowA.input, false);
	assert.equal(rowA.badge.textContent, 'Off');
	assert.equal(
		rowA.badge.getAttribute('data-ran-booster-badge-intent'),
		'none'
	);

	// Fallback path without window.ranBoosterBadge.
	const fallback = Function(
		'window',
		'wp',
		`"use strict"; ${helperSource} return syncPreviewToggleBadge;`
	)({}, observationI18n);
	const rowB = makeRow();
	fallback(rowB.input, true);
	assert.equal(rowB.badge.textContent, 'On');
	assert.equal(
		rowB.badge.className,
		'ran-wp-ui-text is-body-sm ran-wp-ui-badge is-stable-intent'
	);
	assert.equal(
		rowB.badge.getAttribute('data-ran-booster-badge-intent'),
		'stable'
	);

	fallback(rowB.input, false);
	assert.equal(rowB.badge.textContent, 'Off');
	assert.equal(
		rowB.badge.className,
		'ran-wp-ui-text is-body-sm ran-wp-ui-badge is-none-intent'
	);
	assert.equal(
		rowB.badge.getAttribute('data-ran-booster-badge-intent'),
		'none'
	);

	// Install workflow hooks syncInstallChannelBadge on change, reset, and init.
	assert.match(
		source,
		/channelControl\?\.addEventListener\('change', \(\) => \{\s*scheduleDiscovery\(\{ autoSelect: false \}\);\s*syncInstallChannelBadge\(\);\s*\}\);/
	);
	assert.match(
		source,
		/form\.addEventListener\('reset',[\s\S]*syncInstallChannelBadge/
	);
});

test('openConnectReleaseDialog renders replace, older-version backup warning, and working-copy link-only modals and forwards exact flags', () => {
	const makeNode = (tag) => {
		const attrs = new Map();
		const listeners = new Map();
		const node = {
			tagName: tag.toUpperCase(),
			className: '',
			textContent: '',
			href: '',
			type: '',
			hidden: false,
			disabled: false,
			required: false,
			checked: false,
			parentNode: null,
			children: [],
			setAttribute(name, value) {
				attrs.set(name, String(value));
			},
			getAttribute(name) {
				return attrs.has(name) ? attrs.get(name) : null;
			},
			hasAttribute(name) {
				return attrs.has(name);
			},
			appendChild(child) {
				child.parentNode = this;
				this.children.push(child);
				return child;
			},
			append(...nodes) {
				for (const child of nodes) {
					child.parentNode = this;
					this.children.push(child);
				}
			},
			replaceChildren(...nodes) {
				for (const existing of this.children) {
					existing.parentNode = null;
				}
				this.children = [];
				for (const child of nodes) {
					child.parentNode = this;
					this.children.push(child);
				}
			},
			querySelector(selector) {
				const classMatch = /^\.([a-z0-9_-]+)$/i.exec(selector);
				if (classMatch) {
					const className = classMatch[1];
					for (const child of this.children) {
						const found = child.find?.((candidate) =>
							String(candidate.className || '')
								.split(/\s+/)
								.includes(className)
						);
						if (found) {
							return found;
						}
					}
					return null;
				}
				const attrMatch = /^\[([a-z0-9-]+)\]$/.exec(selector);
				if (!attrMatch) {
					return null;
				}
				const attrName = attrMatch[1];
				for (const child of this.children) {
					const found = child.find?.((candidate) =>
						candidate.hasAttribute?.(attrName)
					);
					if (found) {
						return found;
					}
				}
				return null;
			},
			addEventListener(type, listener) {
				if (!listeners.has(type)) {
					listeners.set(type, []);
				}
				listeners.get(type).push(listener);
			},
			dispatch(type) {
				for (const listener of listeners.get(type) || []) {
					listener();
				}
			},
			find(predicate) {
				if (predicate(this)) {
					return this;
				}
				for (const child of this.children) {
					const match = child?.find?.(predicate);
					if (match) {
						return match;
					}
				}
				return null;
			},
		};
		return node;
	};

	const runModal = ({
		type = 'plugin',
		workingCopy = false,
		isOlder = false,
		marker = '.git',
		openDialogMode = 'normal',
	}) => {
		const opened = [];
		const noticeIntents = [];
		const installCalls = [];
		const errorNotices = [];
		const doc = { createElement: makeNode, body: makeNode('body') };
		const card = makeNode('div');
		doc.body.appendChild(card);
		const form = makeNode('form');
		form.ownerDocument = doc;
		const providerSelect = makeNode('select');
		providerSelect.className = 'ran-booster-provider-input';
		providerSelect.value = 'gh';
		const providerOption = makeNode('option');
		providerOption.value = 'gh';
		providerOption.setAttribute('data-label', 'GitHub');
		providerOption.textContent = 'GitHub';
		providerSelect.appendChild(providerOption);
		providerSelect.selectedOptions = [providerOption];
		form.appendChild(providerSelect);
		card.appendChild(form);
		const selectedOption = {
			value: type === 'theme' ? 'example' : 'example/example.php',
			textContent: 'Example Package',
			getAttribute(name) {
				return name === 'data-working-copy' ? marker : '';
			},
		};
		const connectWrapper = {
			getAttribute(name) {
				return name === 'data-ran-booster-connect-docs-url'
					? 'https://example.test/docs#local-development'
					: '';
			},
		};
		const submitter = { focus() {} };
		const win = {
			ranBoosterNotice: {
				create(intent) {
					noticeIntents.push(intent);
					const host = makeNode('div');
					const content = makeNode('div');
					host.appendChild(content);
					return { host, content };
				},
			},
		};
		const dialogSource = fs.readFileSync(
			new URL('../../assets/ran-booster-dialog.js', import.meta.url),
			'utf8'
		);
		const loadOpenConsentDialog = (targetWindow) => {
			const start = dialogSource.indexOf('\tfunction openConsentDialog(');
			assert.notEqual(start, -1, 'openConsentDialog must exist.');
			const bodyStart = dialogSource.indexOf(') {', start);
			assert.notEqual(
				bodyStart,
				-1,
				'openConsentDialog must have a body.'
			);
			let depth = 0;
			let end = -1;
			for (let i = bodyStart + 2; i < dialogSource.length; i++) {
				if (dialogSource[i] === '{') {
					depth += 1;
				} else if (dialogSource[i] === '}' && --depth === 0) {
					end = i + 1;
					break;
				}
			}
			assert.notEqual(end, -1, 'openConsentDialog must be complete.');
			return Function(
				'window',
				'openDialog',
				`"use strict";
				${dialogSource.slice(start, end)}
				return openConsentDialog;`
			)(targetWindow, targetWindow.ranBoosterOpenDialog);
		};
		if (openDialogMode === 'normal') {
			win.ranBoosterOpenDialog = (trigger, body, options) => {
				// Match ran-booster-dialog.js: every moved node must already have a parentNode.
				const moved = [body, options?.footer].filter(Boolean);
				if (!moved.every((node) => node.parentNode)) {
					return null;
				}
				let closed = false;
				const handle = {
					close() {
						closed = true;
						options?.onClose?.();
					},
				};
				opened.push({
					trigger,
					body,
					options,
					bodyParent: body.parentNode,
					footerParent: options?.footer?.parentNode ?? null,
					isClosed: () => closed,
				});
				return handle;
			};
			win.ranBoosterOpenDialog.consent = loadOpenConsentDialog(win);
		} else if (openDialogMode === 'returns-null') {
			win.ranBoosterOpenDialog = () => null;
			win.ranBoosterOpenDialog.consent = loadOpenConsentDialog(win);
		}
		const fn = Function(
			'config',
			'wp',
			'window',
			'document',
			'form',
			'connectPackageName',
			'connectWorkingCopyMarker',
			'connectDocsUrl',
			'selectedRelease',
			'setInstallSubmitBusy',
			'installRelease',
			'showInstallErrorNotice',
			`"use strict";
			${declaration('openConnectReleaseDialog')}
			return openConnectReleaseDialog;`
		)(
			{ type },
			{
				i18n: {
					__: (text) => text,
					sprintf: (tpl, ...args) => {
						let i = 0;
						return tpl.replace(/%(?:\d+\$)?s/g, (match) => {
							const numbered = /^%(\d+)\$s$/.exec(match);
							if (numbered) {
								return String(
									args[Number(numbered[1]) - 1] ?? ''
								);
							}
							return String(args[i++] ?? '');
						});
					},
				},
			},
			win,
			doc,
			form,
			() => selectedOption.textContent,
			() => selectedOption.getAttribute('data-working-copy'),
			connectWrapper.getAttribute('data-ran-booster-connect-docs-url'),
			{ id: '42', tag: 'v1.2.3', version: '1.2.3' },
			() => ({ updateLabel() {}, restore() {} }),
			(...args) => installCalls.push(args),
			(message) => errorNotices.push(message)
		);

		fn(submitter, {
			workingCopy,
			isOlder,
		});

		const dialogHost = card.querySelector(
			'[data-ran-booster-connect-release-dialog-host]'
		);
		if (openDialogMode !== 'normal') {
			return {
				opened,
				installCalls,
				errorNotices,
				dialogHost,
			};
		}

		assert.equal(opened.length, 1);
		const dialog = opened[0];
		assert.ok(dialogHost);
		assert.equal(dialogHost.hidden, true);
		assert.equal(dialog.bodyParent, dialogHost);
		assert.equal(dialog.footerParent, dialogHost);
		const checkboxes = [];
		const collectCheckboxes = (node) => {
			if (node.tagName === 'INPUT' && node.type === 'checkbox') {
				checkboxes.push(node);
			}
			(node.children || []).forEach(collectCheckboxes);
		};
		collectCheckboxes(dialog.body);
		const checkbox = checkboxes[0] || null;
		const consentLabels = [];
		const collectLabels = (node) => {
			if (node.tagName === 'LABEL') {
				const span = (node.children || []).find(
					(child) => child.tagName === 'SPAN'
				);
				if (span) {
					consentLabels.push(span.textContent);
				}
			}
			(node.children || []).forEach(collectLabels);
		};
		collectLabels(dialog.body);
		const buttons = dialog.options.footer.children.filter(
			(node) => node.tagName === 'BUTTON'
		);
		const cancelButton = buttons[0];
		const confirmButton = buttons[1];
		assert.equal(
			dialog.options.footer.className,
			'ran-booster-switch-dialog__actions'
		);
		assert.ok(cancelButton);
		const cancelClasses = cancelButton.className.split(/\s+/);
		assert.ok(cancelClasses.includes('is-neutral'));
		assert.ok(cancelClasses.includes('is-outline'));
		assert.equal(cancelClasses.includes('is-minimal'), false);
		assert.ok(checkbox);
		assert.ok(confirmButton);
		const confirmClasses = confirmButton.className.split(/\s+/);
		assert.ok(confirmClasses.includes('is-brand'));
		assert.ok(confirmClasses.includes('is-solid'));
		assert.equal(confirmButton.disabled, true);
		confirmButton.dispatch('click');
		assert.equal(installCalls.length, 0);

		checkboxes.forEach((box, idx) => {
			box.checked = true;
			box.dispatch('change');
			if (idx < checkboxes.length - 1) {
				assert.equal(
					confirmButton.disabled,
					true,
					'Confirm must stay disabled until every required consent box is checked.'
				);
			}
		});
		assert.equal(confirmButton.disabled, false);
		confirmButton.dispatch('click');
		assert.equal(dialog.isClosed(), true);
		assert.equal(dialogHost.children.length, 0);
		assert.equal(installCalls.length, 1);

		return {
			dialog,
			checkbox,
			checkboxes,
			consentLabels,
			confirmButton,
			noticeIntents,
			installOptions: installCalls[0][2],
		};
	};

	const normal = runModal({});
	assert.equal(normal.dialog.options.title, 'Connect installed plugin');
	assert.equal(
		normal.dialog.options.description,
		'Replace the files of Example Package?'
	);
	assert.equal(
		normal.dialog.body.find((node) => node.tagName === 'P')?.textContent,
		'When connecting an already installed plugin, Booster downloads and replaces its files from GitHub (release v1.2.3). Any file changes you have made locally will be lost.'
	);
	assert.equal(
		normal.dialog.body.find((node) => node.tagName === 'SPAN')?.textContent,
		'I understand this will replace the installed files.'
	);
	assert.equal(
		normal.checkbox.getAttribute(
			'data-ran-booster-connect-release-consent'
		),
		'replace'
	);
	assert.equal(normal.confirmButton.textContent, 'Replace files and connect');
	assert.deepEqual(normal.noticeIntents, []);
	assert.deepEqual(normal.installOptions, {
		connect: true,
		workingCopy: false,
		confirmReplace: true,
		confirmOlder: false,
	});

	const normalTheme = runModal({ type: 'theme' });
	assert.equal(normalTheme.dialog.options.title, 'Connect installed theme');
	assert.equal(
		normalTheme.dialog.options.description,
		'Replace the files of Example Package?'
	);
	assert.equal(
		normalTheme.dialog.body.find((node) => node.tagName === 'P')
			?.textContent,
		'When connecting an already installed theme, Booster downloads and replaces its files from GitHub (release v1.2.3). Any file changes you have made locally will be lost.'
	);

	const older = runModal({ isOlder: true });
	assert.equal(older.dialog.options.title, 'Connect installed plugin');
	assert.equal(
		older.dialog.options.description,
		'Replace the files of Example Package?'
	);
	assert.equal(older.checkboxes.length, 2);
	assert.equal(
		older.checkboxes[0].getAttribute(
			'data-ran-booster-connect-release-consent'
		),
		'replace'
	);
	assert.equal(
		older.checkboxes[1].getAttribute(
			'data-ran-booster-connect-release-consent'
		),
		'older'
	);
	assert.deepEqual(older.consentLabels, [
		'I understand this will replace the installed files.',
		'I have a database backup. Install the older release.',
	]);
	assert.deepEqual(older.noticeIntents, ['warning']);
	assert.deepEqual(older.installOptions, {
		connect: true,
		workingCopy: false,
		confirmReplace: true,
		confirmOlder: true,
	});

	const working = runModal({
		type: 'theme',
		workingCopy: true,
		marker: '.git',
	});
	assert.equal(
		working.dialog.options.title,
		'Connect Example Package without changing files?'
	);
	assert.equal(
		working.checkbox.getAttribute(
			'data-ran-booster-connect-release-consent'
		),
		'working'
	);
	assert.equal(working.confirmButton.textContent, 'Connect theme');
	const docsLink = working.dialog.body.find((node) => node.tagName === 'A');
	assert.equal(docsLink?.href, 'https://example.test/docs#local-development');
	assert.deepEqual(working.installOptions, {
		connect: true,
		workingCopy: true,
		confirmReplace: false,
		confirmOlder: false,
	});

	// Fail closed when ranBoosterOpenDialog is absent or returns null: never replace or link without consent.
	for (const openDialogMode of ['missing', 'returns-null']) {
		for (const scenario of [
			{ workingCopy: false, isOlder: false },
			{ workingCopy: false, isOlder: true },
			{ workingCopy: true, isOlder: false },
		]) {
			const blocked = runModal({ ...scenario, openDialogMode });
			assert.equal(blocked.opened.length, 0);
			assert.equal(blocked.installCalls.length, 0);
			assert.equal(blocked.errorNotices.length, 1);
			assert.match(blocked.errorNotices[0], /No files were changed\./);
			if (blocked.dialogHost) {
				assert.equal(blocked.dialogHost.children.length, 0);
			}
		}
	}
});

test('Releases Connect field error messages cover folder mismatch and working-copy Update URI failures', () => {
	const fn = Function(
		'config',
		'wp',
		'selectedRelease',
		'isBranchPaused',
		'rateLimitMessage',
		`"use strict";
		${declaration('releaseFieldErrorMessage')}
		return releaseFieldErrorMessage;`
	)(
		{ type: 'plugin' },
		{
			i18n: {
				__: (text) => text,
				sprintf: (tpl, ...args) => {
					let i = 0;
					return tpl.replace(/%(?:\d+\$)?s/g, (match) => {
						const numbered = /^%(\d+)\$s$/.exec(match);
						if (numbered) {
							return String(args[Number(numbered[1]) - 1] ?? '');
						}
						return String(args[i++] ?? '');
					});
				},
			},
		},
		{ id: '42', tag: 'v1.2.3', version: '1.2.3' },
		() => false,
		() => ''
	);

	assert.match(
		fn('connect_folder_mismatch'),
		/different folder or main file than the installed plugin/
	);
	assert.match(
		fn('installed_update_uri_missing'),
		/has no Update URI for this repository/
	);
	assert.match(
		fn('installed_update_uri_mismatch'),
		/doesn't match this repository/
	);
});
