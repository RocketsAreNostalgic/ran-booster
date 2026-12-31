import assert from 'node:assert/strict';
import fs from 'node:fs';
import test from 'node:test';
import {
	contrastRatio,
	findCssRule,
	loadFunction,
	makeEl,
	makeEvent,
	parseTopLevelCssRules,
	readAsset,
	resolveColorToken,
	runAsset,
	stripCssComments,
} from './helpers.mjs';

/*
 * Popover trigger weight, optical anchor alignment, interactive state parity,
 * WCAG 2.2 AA contrast ratios, and forced-colors contracts across both the
 * JS-enhanced @wordpress/ui Popover.Trigger and the no-JS <details><summary>
 * fallback (#2659).
 */

const mediaRules = (css, query) =>
	[
		...css.matchAll(
			new RegExp(
				`@media\\s+${query}\\s*\\{((?:[^{}]*\\{[^}]*\\})*[^{}]*)\\}`,
				'g'
			)
		),
	].flatMap((match) => parseTopLevelCssRules(match[1]));

function mixSrgb(hexA, pctA, hexB) {
	const channels = (hex) => {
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
	};
	const a = channels(hexA);
	const b = channels(hexB);
	const t = pctA / 100;
	return (
		'#' +
		[0, 1, 2]
			.map((i) =>
				Math.round(a[i] * t + b[i] * (1 - t))
					.toString(16)
					.padStart(2, '0')
			)
			.join('')
	);
}

const foundations = stripCssComments(
	readAsset('ran-booster/00-foundations.css')
);
const primitives = stripCssComments(
	readAsset('ran-booster/25-admin-primitives.css')
);
const primitiveRules = parseTopLevelCssRules(primitives);
const popoverPhp = fs.readFileSync(
	new URL('../../RAN/Admin/Component/Popover.php', import.meta.url),
	'utf8'
);

test('popover anchor aligns triggers optically and resets subject block margins across all five call sites', () => {
	const anchor = findCssRule(primitiveRules, '.ran-booster-popover-anchor');
	assert.match(anchor, /\bdisplay:\s*flex;/);
	assert.match(anchor, /\bflex-wrap:\s*wrap;/);
	assert.match(anchor, /\balign-items:\s*center;/);
	assert.doesNotMatch(anchor, /\balign-items:\s*baseline;/);
	assert.match(anchor, /\bcolumn-gap:\s*var\(--ran-booster-space-6\);/);
	assert.match(anchor, /\brow-gap:\s*var\(--ran-booster-space-4\);/);

	const subjectReset = findCssRule(
		primitiveRules,
		'.ran-booster-admin .ran-booster-popover-anchor > :is(p.description, h2, h3, h4, h5, h6)'
	);
	assert.match(subjectReset, /\bmargin-block:\s*0;/);

	const descMargin = findCssRule(
		primitiveRules,
		'.ran-booster-admin .ran-booster-popover-anchor:has(> p.description)'
	);
	assert.match(
		descMargin,
		/\bmargin-block-start:\s*var\(--ran-booster-space-5\);/
	);

	const titleMargin = findCssRule(
		primitiveRules,
		'.ran-booster-admin .ran-booster-popover-anchor:has(> .ran-booster-section__title)'
	);
	assert.match(
		titleMargin,
		/\bmargin-block-end:\s*var\(--ran-booster-card-heading-gap\);/
	);
});

test('closed no-JS details and enhanced host share 24px flex parity while hidden and open states remain authoritative', () => {
	const inlineHost = findCssRule(
		primitiveRules,
		'.ran-booster-popover:where(:not([hidden], [open])), .ran-booster-popover__host:where(:not([hidden]))'
	);
	assert.match(inlineHost, /\bdisplay:\s*inline-flex;/);
	assert.match(inlineHost, /\bflex:\s*none;/);
	assert.match(inlineHost, /\balign-items:\s*center;/);

	assert.match(
		findCssRule(primitiveRules, '.ran-booster-popover[hidden]'),
		/\bdisplay:\s*none;/
	);
	const openDetails = findCssRule(
		primitiveRules,
		'.ran-booster-popover[open]'
	);
	assert.match(openDetails, /\bdisplay:\s*block;/);
	assert.match(openDetails, /\bflex-basis:\s*100%;/);
});

test('popover triggers meet WCAG 2.2 AA target size, visual weight, contrast, and distinct rest/hover/open/focus states', () => {
	const triggerSelector =
		'.ran-booster-popover > summary, .ran-booster-popover__trigger';
	// Top-level rule parsing excludes @media (forced-colors: active) duplicates.
	assert.equal(
		primitiveRules.filter((rule) => rule.selector === triggerSelector)
			.length,
		1
	);

	const sharedGeometry = findCssRule(
		primitiveRules,
		'.ran-booster-popover > summary, .ran-booster-popover__trigger, .ran-booster-popover__close'
	);
	assert.match(
		sharedGeometry,
		/\bmin-inline-size:\s*var\(--ran-booster-space-24\);/
	);
	assert.match(
		sharedGeometry,
		/\bmin-block-size:\s*var\(--ran-booster-space-24\);/
	);

	const rest = findCssRule(primitiveRules, triggerSelector);
	assert.match(rest, /\bposition:\s*relative;/);
	assert.match(rest, /\bborder:\s*0;/);
	assert.match(rest, /\bborder-radius:\s*var\(--ran-booster-radius-pill\);/);
	assert.match(rest, /\bbackground:\s*transparent;/);
	assert.match(rest, /\bcolor:\s*var\(--ran-booster-link\);/);

	const restRing = findCssRule(
		primitiveRules,
		'.ran-booster-popover > summary::before, .ran-booster-popover__trigger::before'
	);
	assert.match(restRing, /\bcontent:\s*"";/);
	assert.match(restRing, /\bposition:\s*absolute;/);
	assert.match(restRing, /\binset:\s*0;/);
	assert.match(restRing, /\bbox-sizing:\s*border-box;/);
	assert.match(restRing, /\binline-size:\s*var\(--ran-booster-space-16\);/);
	assert.match(restRing, /\bblock-size:\s*var\(--ran-booster-space-16\);/);
	assert.match(restRing, /\bmargin:\s*auto;/);
	assert.match(
		restRing,
		/\bborder:\s*1\.5px solid var\(--ran-booster-link\);/
	);
	assert.match(
		restRing,
		/\bborder-radius:\s*var\(--ran-booster-radius-pill\);/
	);
	assert.match(
		restRing,
		/\bbackground:\s*var\(--ran-booster-surface-info\);/
	);
	assert.match(restRing, /\bpointer-events:\s*none;/);

	const hover = findCssRule(
		primitiveRules,
		'.ran-booster-popover > summary:hover, .ran-booster-popover__trigger:hover'
	);
	assert.match(hover, /\bcolor:\s*var\(--ran-booster-text-info-strong\);/);

	const hoverRing = findCssRule(
		primitiveRules,
		'.ran-booster-popover > summary:hover::before, .ran-booster-popover__trigger:hover::before'
	);
	assert.match(
		hoverRing,
		/\bborder-color:\s*var\(--ran-booster-text-info-strong\);/
	);
	const hoverMix = hoverRing.match(
		/background:\s*color-mix\(\s*in srgb,\s*var\(--ran-booster-link\)\s+(\d+)%,\s*var\(--ran-booster-surface\)\s*\);/
	);
	assert.ok(
		hoverMix,
		'Expected hover background color-mix on popover trigger rings'
	);

	const open = findCssRule(
		primitiveRules,
		'.ran-booster-popover[open] > summary, .ran-booster-popover[open] > summary:hover, .ran-booster-popover__trigger[data-popup-open], .ran-booster-popover__trigger[data-popup-open]:hover'
	);
	assert.match(open, /\bcolor:\s*var\(--ran-booster-surface\);/);

	const openRing = findCssRule(
		primitiveRules,
		'.ran-booster-popover[open] > summary::before, .ran-booster-popover__trigger[data-popup-open]::before'
	);
	assert.match(openRing, /\bborder-color:\s*var\(--ran-booster-link\);/);
	assert.match(openRing, /\bbackground:\s*var\(--ran-booster-link\);/);

	const openHoverRing = findCssRule(
		primitiveRules,
		'.ran-booster-popover[open] > summary:hover::before, .ran-booster-popover__trigger[data-popup-open]:hover::before'
	);
	assert.match(
		openHoverRing,
		/\bborder-color:\s*var\(--ran-booster-text-info-strong\);/
	);
	assert.match(
		openHoverRing,
		/\bbackground:\s*var\(--ran-booster-text-info-strong\);/
	);

	const focus = findCssRule(
		primitiveRules,
		'.ran-booster-popover > summary:focus-visible, .ran-booster-popover__trigger:focus-visible'
	);
	assert.match(
		focus,
		/\boutline:\s*2px solid var\(--ran-booster-focus-color\);/
	);
	assert.match(focus, /\boutline-offset:\s*0;/);

	const icon = findCssRule(primitiveRules, '.ran-booster-popover__icon');
	assert.match(icon, /\bposition:\s*relative;/);
	assert.match(icon, /\bz-index:\s*1;/);
	assert.match(icon, /\bdisplay:\s*block;/);
	assert.match(icon, /\bflex:\s*none;/);
	assert.doesNotMatch(icon, /\bstroke-width:/);

	const iconSlot = findCssRule(
		primitiveRules,
		'.ran-booster-popover__icon-slot'
	);
	assert.match(iconSlot, /\bposition:\s*relative;/);
	assert.match(iconSlot, /\bz-index:\s*1;/);

	assert.doesNotMatch(popoverPhp, /NoticeIcon::status_markup\(/);
	assert.match(
		popoverPhp,
		/<svg class="ran-booster-popover__icon" xmlns="http:\/\/www\.w3\.org\/2000\/svg" viewBox="0 0 16 16" width="14" height="14" fill="none" aria-hidden="true" focusable="false"><circle cx="8" cy="4\.4" r="1\.1" fill="currentColor"\/><path d="M8 7\.5V12" stroke="currentColor" stroke-width="1\.8" stroke-linecap="round"\/><\/svg>/
	);

	// Verify computed WCAG 2.2 AA contrast ratios from 00-foundations.css tokens.
	const surface = resolveColorToken(foundations, '--ran-booster-surface');
	const surfaceSubtle = resolveColorToken(
		foundations,
		'--ran-booster-surface-subtle'
	);
	const surfaceInfo = resolveColorToken(
		foundations,
		'--ran-booster-surface-info'
	);
	const link = resolveColorToken(foundations, '--ran-booster-link');
	const infoStrong = resolveColorToken(
		foundations,
		'--ran-booster-text-info-strong'
	);
	const hoverBg = mixSrgb(link, Number(hoverMix[1]), surface);

	for (const [label, fg, bg, minRatio] of [
		['rest icon on info tint', link, surfaceInfo, 4.5],
		['rest border on white surface', link, surface, 3.0],
		['rest border on subtle surface', link, surfaceSubtle, 3.0],
		['rest border on info tint', link, surfaceInfo, 3.0],
		['hover icon on hover tint', infoStrong, hoverBg, 4.5],
		['hover border on white surface', infoStrong, surface, 3.0],
		['hover border on subtle surface', infoStrong, surfaceSubtle, 3.0],
		['open icon on link fill', surface, link, 4.5],
		['open fill on white surface', link, surface, 3.0],
		['open fill on subtle surface', link, surfaceSubtle, 3.0],
		['open+hover icon on strong info fill', surface, infoStrong, 4.5],
		['open+hover fill on subtle surface', infoStrong, surfaceSubtle, 3.0],
	]) {
		assert.ok(
			contrastRatio(fg, bg) >= minRatio,
			`${label} (${fg} on ${bg}) must meet ${minRatio.toFixed(1)}:1`
		);
	}
});

test('popup close button stays round and borderless and forced-colors active preserves trigger states', () => {
	const close = findCssRule(primitiveRules, '.ran-booster-popover__close');
	assert.match(close, /\bborder:\s*0;/);
	assert.match(close, /\bborder-radius:\s*var\(--ran-booster-radius-pill\);/);
	assert.match(close, /\bbackground:\s*transparent;/);
	assert.match(close, /\bcolor:\s*var\(--ran-booster-text-muted\);/);

	const forced = mediaRules(primitives, '\\(forced-colors:\\s*active\\)');
	const forcedTrigger = findCssRule(
		forced,
		'.ran-booster-popover > summary, .ran-booster-popover__trigger, .ran-booster-popover > summary:hover, .ran-booster-popover__trigger:hover'
	);
	assert.match(forcedTrigger, /\bbackground:\s*transparent;/);
	assert.match(forcedTrigger, /\bcolor:\s*ButtonText;/);

	const forcedRestRing = findCssRule(
		forced,
		'.ran-booster-popover > summary::before, .ran-booster-popover__trigger::before'
	);
	assert.match(forcedRestRing, /\bborder-color:\s*ButtonBorder;/);
	assert.match(forcedRestRing, /\bbackground:\s*ButtonFace;/);

	const forcedHoverRing = findCssRule(
		forced,
		'.ran-booster-popover > summary:hover::before, .ran-booster-popover__trigger:hover::before'
	);
	assert.match(forcedHoverRing, /\bborder-color:\s*Highlight;/);
	assert.match(forcedHoverRing, /\bbackground:\s*ButtonFace;/);

	const forcedOpenTrigger = findCssRule(
		forced,
		'.ran-booster-popover[open] > summary, .ran-booster-popover[open] > summary:hover, .ran-booster-popover__trigger[data-popup-open], .ran-booster-popover__trigger[data-popup-open]:hover'
	);
	assert.match(forcedOpenTrigger, /\bbackground:\s*transparent;/);
	assert.match(forcedOpenTrigger, /\bcolor:\s*HighlightText;/);

	const forcedOpenRing = findCssRule(
		forced,
		'.ran-booster-popover[open] > summary::before, .ran-booster-popover[open] > summary:hover::before, .ran-booster-popover__trigger[data-popup-open]::before, .ran-booster-popover__trigger[data-popup-open]:hover::before'
	);
	assert.match(forcedOpenRing, /\bborder-color:\s*Highlight;/);
	assert.match(forcedOpenRing, /\bbackground:\s*Highlight;/);

	const forcedFocus = findCssRule(
		forced,
		'.ran-booster-popover > summary:focus-visible, .ran-booster-popover__trigger:focus-visible, .ran-booster-popover__close:focus-visible'
	);
	assert.match(forcedFocus, /\boutline-color:\s*Highlight;/);
});

test('source-choice card elevates popover triggers above stretched card overlay and release-track anchor keeps spacing', () => {
	const packageSettingsRules = parseTopLevelCssRules(
		stripCssComments(readAsset('ran-booster/65-package-settings.css'))
	);

	const sourceLayer = findCssRule(
		packageSettingsRules,
		'.ran-booster-source-choice :is(.ran-booster-popover, .ran-booster-popover__host)'
	);
	assert.match(sourceLayer, /\bposition:\s*relative;/);
	assert.match(sourceLayer, /\bz-index:\s*1;/);

	const sourceAnchor = findCssRule(
		packageSettingsRules,
		'.ran-booster-source-choice .ran-booster-popover-anchor'
	);
	assert.match(sourceAnchor, /\bflex-wrap:\s*nowrap;/);

	const sourceAnchorOpen = findCssRule(
		packageSettingsRules,
		'.ran-booster-source-choice .ran-booster-popover-anchor:has(> details[open])'
	);
	assert.match(sourceAnchorOpen, /\bflex-wrap:\s*wrap;/);

	const sourceMetaReset = findCssRule(
		packageSettingsRules,
		'.ran-booster-source-choice .ran-booster-popover-anchor > .ran-booster-source-choice__meta'
	);
	assert.match(sourceMetaReset, /\bflex:\s*0\s+1\s+auto;/);
	assert.match(sourceMetaReset, /\bmin-inline-size:\s*0;/);
	assert.match(sourceMetaReset, /\bmargin-block-start:\s*0;/);

	const trackAnchor = findCssRule(
		packageSettingsRules,
		'.ran-booster-admin fieldset.ran-booster-release-track-control + .ran-booster-popover-anchor'
	);
	assert.match(trackAnchor, /\bmax-inline-size:\s*720px;/);
	assert.match(
		trackAnchor,
		/\bmargin-block:\s*var\(--ran-booster-space-8\)\s+0;/
	);

	// Disabled source-choice cards dim chrome/copy individually so the operable Popover trigger retains full contrast.
	const disabledCardChrome = findCssRule(
		packageSettingsRules,
		'.ran-booster-admin .ran-booster-package-source-shell:is(:disabled, .is-disabled) .ran-booster-source-choice :is( .ran-booster-source-choice__header, small, .ran-booster-source-choice__meta )'
	);
	assert.match(disabledCardChrome, /\bopacity:\s*0\.62;/);
	assert.equal(
		packageSettingsRules.some(
			(rule) =>
				rule.selector.includes('.ran-booster-source-choices') &&
				/\bopacity:/.test(rule.body)
		),
		false,
		'Disabled source-choices container must not apply subtree opacity that dims the operable Popover trigger'
	);
});

test('popover positioner stacks above open dialogs and modal notices reset horizontal inset in LTR and RTL', () => {
	const positioner = findCssRule(
		primitiveRules,
		'div:has(> .ran-booster-popover__popup)'
	);
	assert.match(
		positioner,
		/(?:^|[\s;])--wp-ui-popover-z-index:\s*calc\(var\(--ran-booster-layer-modal\)\s*\+\s*1\);/
	);

	const modalNotice = findCssRule(
		primitiveRules,
		':is(.ran-booster-ui-dialog-portal, .ran-booster-credential-modal__form) .notice.ran-wp-ui-notice'
	);
	assert.match(modalNotice, /\bmargin-inline:\s*0;/);
	assert.doesNotMatch(modalNotice, /\bmargin-(?:left|right):/);
});

test('popover inside a dialog un-inerts the compat overlay slot, consumes Escape first, and closes on form reset', () => {
	const cardsSource = readAsset('ran-booster-cards.js');
	const source = readAsset('ran-booster-popover.js');
	const compatSlot = makeEl(
		{},
		{ 'data-wp-compat-overlay-slot': '', inert: '' }
	);
	const dialogPortal = makeEl({}, { class: 'ran-booster-ui-dialog-portal' });
	const form = makeEl({
		removeEventListener(type, fn) {
			const list = this._listeners.get(type);
			if (list) {
				this._listeners.set(
					type,
					list.filter((entry) => entry.fn !== fn)
				);
			}
		},
	});
	const trigger = makeEl();
	const summary = makeEl({ textContent: 'About webhook secrets' });
	const content = makeEl({ remove() {} });
	let host = null;
	let docListeners = [];
	const doc = makeEl({
		readyState: 'complete',
		activeElement: null,
		createElement() {
			host = makeEl({
				closestMap: {
					'.ran-booster-ui-dialog-portal': dialogPortal,
					form,
				},
				selectors: { '.ran-booster-popover__trigger': trigger },
				remove() {},
			});
			return host;
		},
		querySelector: (sel) =>
			sel === '[data-wp-compat-overlay-slot][inert]' &&
			compatSlot.hasAttribute('inert')
				? compatSlot
				: null,
		querySelectorAll: (sel) =>
			sel === 'details[data-ran-booster-popover]' ? [details] : [],
		addEventListener(type, fn, capture) {
			docListeners.push({ type, fn, capture: Boolean(capture) });
		},
		removeEventListener(type, fn, capture) {
			docListeners = docListeners.filter(
				(entry) =>
					entry.type !== type ||
					entry.fn !== fn ||
					entry.capture !== Boolean(capture)
			);
		},
	});
	const details = makeEl(
		{
			ownerDocument: doc,
			selectors: {
				':scope > summary': summary,
				':scope > [data-ran-booster-popover-content]': content,
			},
			after() {},
			append() {},
		},
		{ 'data-ran-booster-popover-close-label': 'Close' }
	);

	let stateOpen = false;
	let effectCleanup = null;
	let latestRootProps = null;
	let renderComponent = null;
	function renderTree() {
		const tree = renderComponent();
		latestRootProps = tree.props;
	}
	const win = makeEl({
		ranBoosterUI: {
			version: '0.26.0',
			Popover: {
				Root: 'Root',
				Trigger: 'Trigger',
				Popup: 'Popup',
				Title: 'Title',
				Close: 'Close',
			},
		},
		wp: {
			domReady: (fn) => fn(),
			element: {
				createElement: (type, props, ...children) => ({
					type,
					props,
					children,
				}),
				createRoot: () => ({
					render(el) {
						renderComponent = el.type;
						renderTree();
					},
					unmount() {
						effectCleanup?.();
						effectCleanup = null;
					},
				}),
				flushSync: (fn) => fn(),
				useState(initial) {
					return [
						stateOpen ?? initial,
						(next) => {
							stateOpen = Boolean(next);
							effectCleanup?.();
							effectCleanup = null;
							renderTree();
						},
					];
				},
				useEffect(effect) {
					effectCleanup?.();
					effectCleanup = effect() || null;
				},
			},
		},
	});

	runAsset(cardsSource, { doc, win, globals: { Map, queueMicrotask } });
	runAsset(source, { doc, win, globals: { Map, queueMicrotask } });
	assert.equal(details.hidden, true);
	assert.equal(compatSlot.hasAttribute('inert'), true);

	latestRootProps.onOpenChange(true);
	assert.equal(latestRootProps.open, true);
	assert.equal(compatSlot.hasAttribute('inert'), false);

	const escapeListeners = docListeners.filter(
		(entry) => entry.type === 'keydown' && entry.capture
	);
	assert.ok(escapeListeners.length >= 1);

	let immediateStopped = false;
	const escapeEvent = makeEvent({
		key: 'Escape',
		isComposing: false,
		stopImmediatePropagation() {
			immediateStopped = true;
		},
	});
	escapeListeners.forEach((entry) => entry.fn(escapeEvent));
	assert.equal(escapeEvent.defaultPrevented, true);
	assert.equal(immediateStopped, true);
	assert.equal(latestRootProps.open, false);
	assert.equal(trigger.focusCount, 1);
	assert.equal(compatSlot.hasAttribute('inert'), true);

	latestRootProps.onOpenChange(true);
	assert.equal(latestRootProps.open, true);
	assert.equal(compatSlot.hasAttribute('inert'), false);
	form.fire('reset');
	assert.equal(latestRootProps.open, false);
	assert.equal(compatSlot.hasAttribute('inert'), true);
});

test('dialog wrapTab lets Tab and Shift+Tab pass inside an open popover popup while still trapping stray focus', () => {
	const first = makeEl();
	const last = makeEl();
	const popup = makeEl({}, { class: 'ran-booster-popover__popup' });
	const popoverClose = makeEl({
		closestMap: { '.ran-booster-popover__popup': popup },
	});
	const strayNode = makeEl();
	const portal = { contains: (node) => node === first || node === last };
	const doc = { activeElement: popoverClose };
	const wrapTab = loadFunction(
		readAsset('ran-booster-dialog.js'),
		'wrapTab',
		{ open: true, doc, portal, tabStops: () => [first, last] },
		{ indent: '\t\t' }
	);

	for (const shiftKey of [false, true]) {
		const event = makeEvent({ key: 'Tab', shiftKey });
		wrapTab(event);
		assert.equal(event.defaultPrevented, false);
	}
	assert.equal(first.focusCount, 0);
	assert.equal(last.focusCount, 0);

	doc.activeElement = strayNode;
	const strayForward = makeEvent({ key: 'Tab', shiftKey: false });
	wrapTab(strayForward);
	assert.equal(strayForward.defaultPrevented, true);
	assert.equal(first.focusCount, 1);

	const strayReverse = makeEvent({ key: 'Tab', shiftKey: true });
	wrapTab(strayReverse);
	assert.equal(strayReverse.defaultPrevented, true);
	assert.equal(last.focusCount, 1);
});
