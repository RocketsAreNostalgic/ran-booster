import assert from 'node:assert/strict';
import test from 'node:test';
import vm from 'node:vm';
import {
	createWpStub,
	FakeElement,
	readAsset,
	TestCustomEvent,
} from './helpers.mjs';

const source = readAsset('ran-booster-release-management.js');
const el = (tag, props, attrs) => new FakeElement(tag, props, attrs);
const badgeOf = (n) =>
	n.children.map((c) => c.textContent || '').join('') || n.textContent;
const U = 'https://example.test';
const NOOP = () => {};

function bootCreateHydration(attempted, options = {}) {
	const bBadge = el('span');
	bBadge.appendChild(el('span', { textContent: 'Selected' }));
	const rBadge = el('span');
	const mkBtn = (badge, pressed) => {
		const selectors = { '[data-ran-booster-source-badge]': badge };
		return el('button', { selectors }, { 'aria-pressed': pressed });
	};
	const rBtn = mkBtn(rBadge, 'false');
	const bBtn = mkBtn(bBadge, 'true');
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
	const frag = el(
		'div',
		{ querySelectorAll: qOpt },
		{ 'data-state': 'available' }
	);
	const sSel = {
		'[data-ran-booster-release-select]': el('select'),
		'[data-ran-booster-release-channel-control]': channelControl,
	};
	const dSel = {};
	dSel['[data-ran-booster-package-create]'] = form;
	dSel['[data-ran-booster-source-choice="release_asset"]'] = rBtn;
	dSel['[data-ran-booster-source-choice="branch"]'] = bBtn;
	dSel['[data-ran-booster-release-setup]'] = el('div', { selectors: sSel });
	const tpl = { innerHTML: '', content: { querySelector: () => frag } };
	const createElement = (t) => (t === 'template' ? tpl : el(t));
	const doc = el('document', { selectors: dSel, createElement });

	const timers = [];
	const fetches = [];
	const fetchBodies = [];
	const wp = createWpStub();
	const body = async () => 'data-ran-booster-prospective-list-fragment';
	const fetch = async (url, init) => (
		fetches.push(url),
		fetchBodies.push(init?.body),
		{ ok: true, status: 200, text: body }
	);
	const cfg = { ajaxUrl: `${U}/a`, adminPostUrl: `${U}/p`, type: 'plugin' };
	cfg.supportedProviders = ['gh'];
	cfg.actions = { listCandidates: 'l' };
	cfg.nonces = { listCandidates: '1' };
	const win = { wp, location: { href: `${U}/`, origin: U }, fetch };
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
		flush,
		state,
		channelInput,
		toggleStatus,
		switchEvents,
		fetchBodies,
	};
}

test('attempted create hydration keeps Branch selected until a fresh lookup', async () => {
	const env = bootCreateHydration(true);
	await env.flush();
	assert.equal(env.state(), '1||false|true|false|Selected|Available');
	const detail = { reason: 'lookup', found: true };
	env.doc.fire('ran-booster:repository-context-changed', { detail });
	await env.flush();
	assert.equal(env.state(), '2|release_asset|true|false|true||Selected');
});

test('fresh create hydration without data-ran-booster-attempted auto-selects Releases', async () => {
	const env = bootCreateHydration(false);
	await env.flush();
	assert.equal(env.state(), '1|release_asset|true|false|true||Selected');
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
	assert.equal(env.state(), '1||false|true|false|Selected|Available');
	assert.ok(
		env.fetchBodies[0]?.entries.some(
			([k, v]) => k === 'release_channel' && v === 'prerelease'
		)
	);
});
