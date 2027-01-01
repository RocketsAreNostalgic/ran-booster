import assert from 'node:assert/strict';
import test from 'node:test';
import vm from 'node:vm';
import {
	createWpStub,
	FakeElement,
	readAsset,
	TestCustomEvent,
} from './helpers.mjs';

const source = `${readAsset('ran-booster-release-management-shared.js')}\n${readAsset('ran-booster-release-management-create.js')}`;
const el = (tag, props, attrs) => new FakeElement(tag, props, attrs);
const badgeOf = (n) =>
	n.children.map((c) => c.textContent || '').join('') || n.textContent;
const U = 'https://example.test';
const NOOP = () => {};

function bootCreateHydration(attempted, options = {}) {
	const initialBranchPressed = options.initialBranchPressed ?? 'true';
	const initialReleasePressed = options.initialReleasePressed ?? 'false';
	const bBadge = el('span', { hidden: true });
	const rBadge = el('span', { hidden: true });
	const rDesc = el('span', {
		id: 'ran-booster-release-desc',
		textContent: 'Install published release ZIPs.',
	});
	const mkBtn = (badge, pressed, desc = null) => {
		const selectors = { '[data-ran-booster-source-badge]': badge };
		if (desc) {
			selectors['[data-ran-booster-source-description]'] = desc;
		}
		return el('button', { selectors }, { 'aria-pressed': pressed });
	};
	const rBtn = mkBtn(rBadge, initialReleasePressed, rDesc);
	const bBtn = mkBtn(bBadge, initialBranchPressed);
	const branchInput = el('input', { value: 'main', disabled: false });
	const fSel = {};
	fSel['.ran-booster-provider-input'] = el('select', { value: 'gh' });
	fSel['[name="ran_booster[repository]"]'] = el('input', { value: 'o/r' });
	fSel['[name="ran_booster[branch]"]'] = branchInput;
	const fAttrs = { 'data-ran-booster-package-create': '1' };
	fAttrs['data-ran-booster-repository-found'] = '1';
	if (attempted) {
		fAttrs['data-ran-booster-attempted'] = '';
	}
	if (options.releaseInstallFailed) {
		fAttrs['data-ran-booster-release-install-failed'] = '1';
	}
	if (options.returnReleaseChannel) {
		fAttrs['data-ran-booster-return-release-channel'] =
			options.returnReleaseChannel;
	}
	const form = el('form', { selectors: fSel, dispatchEvent: NOOP }, fAttrs);
	const switchEvents = [];
	const toggleStatus = el(
		'span',
		{
			className:
				'ran-wp-ui-text is-body-sm ran-wp-ui-badge is-draft-intent',
			textContent: 'Inactive',
		},
		{
			'data-ran-booster-badge': '',
			'data-ran-booster-badge-intent': 'draft',
			'data-ran-booster-toggle-status': '',
		}
	);
	const switchRow = el('div', {
		className: 'ran-booster-settings__switch-row',
		selectors: { '[data-ran-booster-toggle-status]': toggleStatus },
	});
	const channelInput = el('input', {
		value: 'prerelease',
		checked: false,
		closest: (selector) =>
			selector === '.ran-booster-settings__switch-row' ? switchRow : null,
		dispatchEvent: (event) => switchEvents.push(event.type),
	});
	const channelControl = el('div', {
		querySelector: (selector) => {
			if (selector === '[data-ran-booster-release-channel]') {
				return channelInput;
			}
			if (selector === '[data-ran-booster-release-channel]:checked') {
				return channelInput.checked ? channelInput : null;
			}
			return null;
		},
	});
	const clicks = [];
	const bind = (t, o, src) =>
		t.addEventListener('click', () => {
			clicks.push(src);
			t.setAttribute('aria-pressed', 'true');
			o.setAttribute('aria-pressed', 'false');
			const detail = { source: src };
			form.fire('ran-booster:package-source-changed', { detail });
		});
	bind(rBtn, bBtn, 'release_asset');
	bind(bBtn, rBtn, 'branch');

	const optA = {
		'data-release-tag': 'v1.0.0',
		'data-release-version': '1.0.0',
	};
	const opt = { value: 'gh-1', getAttribute: (k) => optA[k] ?? null };
	const qOpt = (s) => (s.endsWith('option') ? [opt] : []);
	const makeFrag = () => {
		if (options.fragment) {
			return options.fragment;
		}
		const statusHtmlEl = options.statusHtmlText
			? el('span', {
					childNodes: [
						el('span', { textContent: options.statusHtmlText }),
					],
				})
			: null;
		return el(
			'div',
			{
				querySelectorAll: qOpt,
				selectors: statusHtmlEl
					? {
							'[data-ran-booster-prospective-status-html]':
								statusHtmlEl,
						}
					: null,
			},
			options.fragmentAttrs ?? { 'data-state': 'available' }
		);
	};
	const status = el('div', { hidden: true });
	const statusHeading = el('h4');
	const statusMessage = el('span');
	const retryBtn = el('button', { hidden: true });
	const switchBranchBtn = el('button', { hidden: true });
	const sSel = {
		'[data-ran-booster-release-select]': el('select'),
		'[data-ran-booster-release-channel-control]': channelControl,
		'[data-ran-booster-release-status]': status,
		'[data-ran-booster-release-status-heading]': statusHeading,
		'[data-ran-booster-release-status-message]': statusMessage,
		'[data-ran-booster-release-retry]': retryBtn,
		'[data-ran-booster-release-switch-branch]': switchBranchBtn,
	};
	const dSel = {};
	dSel['[data-ran-booster-package-create]'] = form;
	dSel['[data-ran-booster-source-choice="release_asset"]'] = rBtn;
	dSel['[data-ran-booster-source-choice="branch"]'] = bBtn;
	dSel['[data-ran-booster-release-setup]'] = el('div', { selectors: sSel });
	const createElement = (t) => el(t);
	const createTextNode = (text) => el('#text', { textContent: text });
	const doc = el('document', {
		body: el('body'),
		selectors: dSel,
		createElement,
		createTextNode,
	});

	const timers = [];
	const fetches = [];
	const fetchBodies = [];
	const wp = createWpStub();
	const htmx = {
		async ajax(_verb, url, ctx) {
			fetches.push(url);
			fetchBodies.push(ctx?.values);
			const detail = {
				xhr: { status: 200 },
				serverResponse: 'data-ran-booster-prospective-list-fragment',
				shouldSwap: true,
				isError: false,
			};
			ctx?.target?.fire?.('htmx:beforeSwap', { detail });
			if (detail.shouldSwap && ctx?.target) {
				const frag = makeFrag();
				ctx.target.querySelector = () => frag;
				ctx.target.append(frag);
			}
		},
	};
	const cfg = { ajaxUrl: `${U}/a`, adminPostUrl: `${U}/p`, type: 'plugin' };
	cfg.supportedProviders = ['gh'];
	cfg.actions = { listCandidates: 'l' };
	cfg.nonces = { listCandidates: '1' };
	const win = { wp, location: { href: `${U}/`, origin: U }, htmx };
	win.setTimeout = (fn) => timers.push(fn);
	win.clearTimeout = NOOP;
	win.ranBoosterReleaseManagement = cfg;
	function FormData() {
		this.entries = [];
	}
	Object.assign(FormData.prototype, {
		set(k, v) {
			this.entries.push([k, v]);
		},
		append(k, v) {
			this.entries.push([k, v]);
		},
		delete: NOOP,
	});
	const ctx = {
		window: win,
		document: doc,
		wp,
		URL,
		URLSearchParams,
		FormData,
	};
	ctx.CustomEvent = TestCustomEvent;
	vm.runInNewContext(source, ctx);

	const tick = () => new Promise((r) => setTimeout(r, 0));
	const flush = async () => {
		while (timers.length) {
			timers.shift()();
		}
		await tick();
		await tick();
	};
	const state = () =>
		[
			fetches.length,
			clicks.join(','),
			branchInput.disabled,
			bBtn.getAttribute('aria-pressed'),
			rBtn.getAttribute('aria-pressed'),
			badgeOf(bBadge),
			badgeOf(rBadge),
		].join('|');
	return {
		doc,
		form,
		flush,
		state,
		bBtn,
		rBtn,
		rBadge,
		rDesc,
		status,
		statusHeading,
		statusMessage,
		retryBtn,
		switchBranchBtn,
		channelInput,
		toggleStatus,
		switchEvents,
		fetchBodies,
	};
}

test('attempted create hydration keeps Branch selected until a fresh lookup', async () => {
	const env = bootCreateHydration(true);
	await env.flush();
	assert.equal(env.state(), '1||false|true|false||Available');
	const detail = { reason: 'lookup', found: true };
	env.doc.fire('ran-booster:repository-context-changed', { detail });
	await env.flush();
	assert.equal(env.state(), '2|release_asset|true|false|true||Available');
});

test('fresh create hydration without data-ran-booster-attempted auto-selects Releases', async () => {
	const env = bootCreateHydration(false);
	await env.flush();
	assert.equal(env.state(), '1|release_asset|true|false|true||Available');
});

test('failed release install restoration checks preview channel, syncs switch and badge, and keeps Branch ready while hydrating Releases', async () => {
	const env = bootCreateHydration(false, {
		releaseInstallFailed: true,
		returnReleaseChannel: 'prerelease',
	});
	await env.flush();
	assert.equal(env.channelInput.checked, true);
	assert.equal(env.toggleStatus.textContent, 'Active');
	assert.equal(
		env.toggleStatus.getAttribute('data-ran-booster-badge-intent'),
		'stable'
	);
	assert.equal(
		env.toggleStatus.className,
		'ran-wp-ui-text is-body-sm ran-wp-ui-badge is-stable-intent'
	);
	assert.deepEqual(env.switchEvents, ['ran-booster:ui-switch-update']);
	assert.equal(env.state(), '1||false|true|false||Available');
	assert.ok(
		env.fetchBodies[0]?.entries.some(
			([k, v]) => k === 'release_channel' && v === 'prerelease'
		)
	);
});

test('unavailable Releases check updates Releases card, hides status pane, and falls back to Branch without blocking inspection', async () => {
	const cardDescription =
		"This repository's provider plan does not include published release downloads.";
	const detailText = 'The Git provider plan does not include this feature.';
	const env = bootCreateHydration(false, {
		initialBranchPressed: 'false',
		initialReleasePressed: 'false',
		fragmentAttrs: {
			'data-state': 'unavailable',
			'data-status-heading': 'Published releases could not be checked',
			'data-card-description': cardDescription,
			'data-card-badge': 'Unavailable',
			'data-card-badge-intent': 'none',
		},
		statusHtmlText: detailText,
	});
	await env.flush();

	assert.equal(env.state(), '1|branch|false|true|false||Unavailable');
	assert.equal(env.rDesc.textContent, cardDescription);
	assert.equal(
		env.rBadge.children[0]?.getAttribute('data-ran-booster-badge-intent'),
		'none'
	);
	assert.equal(env.rBtn.getAttribute('aria-disabled'), null);
	assert.equal(env.rBtn.disabled, false);
	assert.equal(env.status.hidden, true);
	assert.equal(
		env.form.getAttribute('data-ran-booster-release-install-blocked'),
		'0'
	);

	// Explicitly clicking Releases reveals the detailed notice + Retry / Use branch actions.
	env.rBtn.click();
	await env.flush();

	assert.equal(
		env.state(),
		'2|branch,release_asset|true|false|true||Unavailable'
	);
	assert.equal(env.status.hidden, false);
	assert.equal(
		env.statusHeading.textContent,
		'Published releases could not be checked'
	);
	assert.equal(badgeOf(env.statusMessage), detailText);
	assert.equal(env.retryBtn.hidden, false);
	assert.equal(env.switchBranchBtn.hidden, false);
	assert.equal(
		env.form.getAttribute('data-ran-booster-release-install-blocked'),
		'1'
	);

	// Clicking Use branch returns selection and keyboard focus to Branch.
	env.switchBranchBtn.click();
	assert.equal(env.bBtn.getAttribute('aria-pressed'), 'true');
	assert.equal(env.rBtn.getAttribute('aria-pressed'), 'false');
	assert.equal(env.bBtn.focusCount, 1);
});

test('unavailable Releases check falls back to Branch when neither card is selected even without autoSelect', async () => {
	const env = bootCreateHydration(true, {
		initialBranchPressed: 'false',
		initialReleasePressed: 'false',
		fragmentAttrs: {
			'data-state': 'unavailable',
			'data-status-heading': 'Published releases could not be checked',
			'data-card-description':
				'Published releases could not be checked right now.',
			'data-card-badge': 'Unavailable',
			'data-card-badge-intent': 'none',
		},
	});
	await env.flush();

	assert.equal(env.state(), '1|branch|false|true|false||Unavailable');
	assert.equal(
		env.rDesc.textContent,
		'Published releases could not be checked right now.'
	);
	assert.equal(env.status.hidden, true);
});

test('unavailable Releases check keeps status visible when Releases is already selected on retry without autoSelect', async () => {
	const env = bootCreateHydration(true, {
		initialBranchPressed: 'false',
		initialReleasePressed: 'true',
		fragmentAttrs: {
			'data-state': 'unavailable',
			'data-status-heading': 'Published releases could not be checked',
			'data-card-description':
				'Published releases could not be checked right now.',
			'data-card-badge': 'Unavailable',
			'data-card-badge-intent': 'none',
		},
	});
	await env.flush();

	assert.equal(env.state(), '1||true|false|true||Unavailable');
	assert.equal(env.status.hidden, false);
	assert.equal(env.retryBtn.hidden, false);
	assert.equal(env.switchBranchBtn.hidden, false);
	assert.equal(
		env.form.getAttribute('data-ran-booster-release-install-blocked'),
		'1'
	);
});
