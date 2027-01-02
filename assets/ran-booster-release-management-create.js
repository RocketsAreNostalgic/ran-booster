/**
 * Declarative HTMX controller for Create and Connect prospective Releases (#2887).
 * Drives eager candidate discovery through the server's `hx-post` / `hx-sync="this:replace"` /
 * `hx-params="none"` setup pane, enforces an explicit non-branch parameter allowlist (#1690),
 * syncs local immutability warnings (#2133), and coordinates installs and Connect dialogs.
 */
const boundForms = new WeakSet();
const boundDocs = new WeakSet();
let activeCleanup = null;

const ALLOWED_FIELDS = [
	'provider',
	'repository',
	'credential_id',
	'provider_repository_id',
	'provider_repository_identity_source',
	'subdirectory',
	'deployment_policy',
	'connect',
];
const BUSY_CLS = [
	'ran-booster-enhanced-mutation__submitter--busy',
	'ran-booster-update-is-active',
];
const $ = (root, sel) => root?.querySelector?.(sel) || null;
const attr = (el, name) => el?.getAttribute?.(name) || '';
const hide = (el, flag = true) => {
	if (el) {
		el.hidden = flag;
	}
};
const toSet = (list) =>
	new Set(
		(Array.isArray(list) ? list : []).filter(
			(v) => typeof v === 'string' && /^[a-z][a-z0-9_-]{0,31}$/.test(v)
		)
	);

/**
 * Read an enabled Create-form field without serializing the enclosing `<form>`.
 *
 * @param {HTMLFormElement} form Create package form.
 * @param {string}          name Full input name.
 * @return {string} Active field value or empty string.
 */
function readField(form, name) {
	for (const el of form.querySelectorAll?.(`[name="${name}"]`) || []) {
		if (
			!el.disabled &&
			(el.type === 'radio' || el.type === 'checkbox' ? el.checked : true)
		) {
			return String(el.value ?? '');
		}
	}
	const named = form.elements?.namedItem?.(name);
	return named && !named.disabled ? String(named.value ?? '') : '';
}

/**
 * Build an allowlisted prospective POST payload omitting `ran_booster[action]`,
 * `ran_booster[branch]` (#1690), and parent-form nonces.
 *
 * @param {HTMLFormElement}        form    Create package form.
 * @param {string}                 type    Package type (`plugin` or `theme`).
 * @param {'stable'|'prerelease'}  channel Release channel.
 * @param {string}                 action  WordPress `admin-post.php` action.
 * @param {Record<string, string>} extra   Operation-specific fields and nonce.
 * @return {Record<string, string>} Whitelisted request parameters.
 */
function buildParams(form, type, channel, action, extra) {
	const out = { action, expected_type: type, release_channel: channel };
	for (const key of ALLOWED_FIELDS) {
		const val = readField(form, `ran_booster[${key}]`);
		if (val !== '') {
			out[`ran_booster[${key}]`] = val;
		}
	}
	return Object.assign(out, extra);
}

function syncBranchDesc(form, card, fallback) {
	const el = $(card, '[data-ran-booster-source-description]');
	if (!el) {
		return;
	}
	const { __, sprintf } = wp.i18n;
	const branch =
		attr(form, 'data-ran-booster-repository-found') === '1'
			? readField(form, 'ran_booster[branch]').trim()
			: '';
	if (!branch) {
		el.textContent = fallback;
		return;
	}
	const auto =
		$(form, '.ran-booster-branch-auto-filled-input')?.value?.trim() || '';
	const tpl =
		!auto || branch === auto
			? /* translators: %s: repository branch name. */
				__('Follows the default branch, %s', 'ran-booster')
			: /* translators: %s: repository branch name. */
				__('Follows branch %s', 'ran-booster');
	const code = document.createElement?.('code');
	if (!code || !el.replaceChildren) {
		el.textContent = sprintf(tpl, branch);
		return;
	}
	const [before = '', after = ''] = sprintf(tpl, '\0').split('\0');
	code.textContent = branch;
	el.replaceChildren(before, code, after);
}

function syncImmutability(form, active, opt, policy, provider, shared) {
	const warn = $(
		form,
		'[data-ran-booster-create-release-not-immutable-warning]'
	);
	if (!warn) {
		return;
	}
	const { __, sprintf } = wp.i18n;
	const show =
		attr(warn, 'data-ran-booster-allow-mutable-release-auto-updates') !==
			'1' &&
		active &&
		Boolean(opt) &&
		String(policy?.value ?? 'manual').trim() === 'automatic' &&
		attr(opt, 'data-publication-immutable') === '0';
	warn.hidden = !show;
	shared.updateDescribedBy?.(policy, warn.id, show);
	if (!show) {
		return;
	}
	const msg = $(
		warn,
		'[data-ran-booster-create-release-not-immutable-message]'
	);
	const ver = attr(opt, 'data-release-version').trim();
	if (msg) {
		msg.textContent = ver
			? sprintf(
					/* translators: %s: release version or tag, for example 1.2.3 or v1.2.3. */
					__(
						"Automatic won't install %s: the release isn't immutable.",
						'ran-booster'
					),
					ver
				)
			: __(
					"Automatic won't install this release: the release isn't immutable.",
					'ran-booster'
				);
	}
	const link = $(
		warn,
		'[data-ran-booster-create-release-not-immutable-action]'
	);
	if (!link) {
		return;
	}
	if (!link._gh && link.getAttribute?.('target') === '_blank') {
		link._gh = Array.from(link.childNodes || []).map((n) =>
			n.cloneNode(true)
		);
	}
	const ghUrl = attr(warn, 'data-ran-booster-github-docs-url').trim();
	const setUrl = attr(warn, 'data-ran-booster-mutable-settings-url').trim();
	const useGh = (provider === '' || provider === 'gh') && Boolean(ghUrl);
	link.hidden = !useGh && !setUrl;
	hide($(warn, '[data-ran-booster-ui-notice-actions]'), link.hidden);
	if (useGh) {
		link.setAttribute?.('href', ghUrl);
		link.setAttribute?.('target', '_blank');
		link.setAttribute?.('rel', 'noopener noreferrer');
		if (link._gh?.length && link.replaceChildren) {
			link.replaceChildren(...link._gh.map((n) => n.cloneNode(true)));
		} else {
			link.textContent = __(
				'Immutable releases documentation',
				'ran-booster'
			);
		}
	} else if (setUrl) {
		link.setAttribute?.('href', setUrl);
		link.removeAttribute?.('target');
		link.removeAttribute?.('rel');
		link.textContent = __(
			'Mutable release auto-update setting',
			'ran-booster'
		);
	}
}

function setErrorNotice(form, shared, content, fallback = '', focus = false) {
	const notice = $(form, '[data-ran-booster-release-install-error]');
	if (!notice) {
		return;
	}
	const host = $(notice, '[data-ran-booster-ui-notice-content]');
	if (!content && !fallback) {
		host?.replaceChildren();
		notice.hidden = true;
		notice.removeAttribute?.('role');
		return;
	}
	if (host) {
		const p = document.createElement('p');
		shared.replaceWithFragmentChildren?.(p, content, fallback);
		host.replaceChildren(p);
	}
	notice.setAttribute?.('role', 'alert');
	notice.setAttribute?.('tabindex', '-1');
	notice.hidden = false;
	const text = (notice.textContent || fallback || '').trim();
	if (text) {
		window.ranBoosterAnnounce?.(text, 'assertive');
	}
	if (focus) {
		notice.focus?.();
		queueMicrotask(() => {
			if (notice.isConnected !== false && !notice.hidden) {
				notice.focus?.();
			}
		});
	}
}

function showFieldError(setup, shared, frag) {
	shared.setDisclosureOpen?.(
		$(setup, '[data-ran-booster-ui-disclosure="package-release-advanced"]'),
		true
	);
	hide($(setup, '[data-ran-booster-release-candidates]'), false);
	const err = $(setup, '[data-ran-booster-release-field-error]');
	const errText = $(setup, '[data-ran-booster-release-field-error-text]');
	shared.replaceWithFragmentChildren?.(
		errText,
		$(frag, '[data-ran-booster-prospective-error-html]')
	);
	hide(err, false);
	hide(
		$(setup, '[data-ran-booster-release-field-actions]'),
		attr(frag, 'data-show-switch-branch') !== '1'
	);
	const sel = $(setup, '[data-ran-booster-release-select]');
	sel?.setAttribute?.('aria-invalid', 'true');
	shared.updateDescribedBy?.(sel, err?.id, true, true);
	sel?.focus?.();
	window.ranBoosterAnnounce?.(
		(errText?.textContent || '').trim(),
		'assertive'
	);
}

function watchInstall(el, onRedirect, onFail, onAbort) {
	let done = false;
	const stop = () => {
		if (!done) {
			done = true;
			handlers.forEach(([n, fn]) => el.removeEventListener?.(n, fn));
		}
	};
	const isRedir = (xhr) =>
		xhr?.status >= 200 &&
		xhr.status < 300 &&
		!xhr.getResponseHeader?.('HX-Location')?.trim() &&
		Boolean(xhr.getResponseHeader?.('HX-Redirect')?.trim());
	const onLoad = (ev) => {
		if (
			!ev?.defaultPrevented &&
			(ev?.detail?.elt || ev?.target) === el &&
			isRedir(ev?.detail?.xhr)
		) {
			onRedirect();
		}
	};
	const onEnd = (ev) => {
		if ((ev?.detail?.elt || ev?.target) !== el) {
			return;
		}
		const d = ev?.detail || {};
		const xhr = d.xhr;
		if (
			ev?.type === 'htmx:afterRequest' &&
			d.successful === undefined &&
			!d.failed &&
			xhr?.status === 0
		) {
			return;
		}
		const bad =
			ev?.type === 'htmx:sendError' ||
			ev?.type === 'htmx:timeout' ||
			d.failed === true ||
			d.successful === false ||
			(typeof xhr?.status === 'number' && xhr.status >= 400);
		stop();
		if (!bad && xhr?.getResponseHeader?.('HX-Redirect')?.trim()) {
			onRedirect();
		} else {
			onFail();
		}
	};
	const handlers = [
		['htmx:beforeOnLoad', onLoad],
		['htmx:afterRequest', onEnd],
		['htmx:sendError', onEnd],
		['htmx:timeout', onEnd],
		[
			'htmx:sendAbort',
			() => {
				stop();
				onAbort?.();
			},
		],
	];
	handlers.forEach(([n, fn]) => el.addEventListener(n, fn));
	return () => {
		if (!done) {
			stop();
			onFail();
		}
	};
}

function initCreateReleases() {
	const shared = window.ranBoosterReleaseShared || {};
	const form = $(document, '[data-ran-booster-package-create]');
	const relRadio = $(
		document,
		'[data-ran-booster-source-choice="release_asset"]'
	);
	const brRadio = $(document, '[data-ran-booster-source-choice="branch"]');
	const setup = $(document, '[data-ran-booster-release-setup]');
	const cfg = window.ranBoosterReleaseManagement;
	if (!cfg || !form || !relRadio || !brRadio || !setup) {
		activeCleanup?.();
		activeCleanup = null;
		return;
	}
	if (boundForms.has(form)) {
		return;
	}
	activeCleanup?.();
	activeCleanup = null;
	boundForms.add(form);

	const { __ } = wp.i18n;
	const relCard =
		relRadio.closest?.('[data-ran-booster-source-card]') || relRadio;
	const brCard =
		brRadio.closest?.('[data-ran-booster-source-card]') || brRadio;
	const actions = $(form, '[data-ran-booster-branch-install-actions]');
	const connectSel = $(form, '[data-ran-booster-connect-select]');
	const brInput =
		$(form, '[name="ran_booster[branch]"]') ||
		form.elements?.namedItem?.('ran_booster[branch]') ||
		null;
	const staticRelDesc =
		$(relCard, '[data-ran-booster-source-description]')?.textContent ||
		__('Install published release ZIPs.', 'ran-booster');
	const staticBrDesc =
		$(brCard, '[data-ran-booster-source-description]')?.textContent ||
		__("Follows the repository's default branch.", 'ran-booster');
	const supported = toSet(cfg.supportedProviders);
	const oneShot = toSet(cfg.oneShotProviders);
	const st = {
		inspectSeq: 0,
		loadedKey: '',
		userSelectedReleaseId: '',
		timer: null,
		pendingDisc: null,
		activeDisc: null,
		cancelYield: null,
		savedBtns: null,
		busyBtn: null,
		dialog: null,
		lastBtn: null,
		programmatic: false,
		inspecting: false,
		installing: false,
		redirecting: false,
		userPicked: Boolean(
			form.hasAttribute?.('data-ran-booster-attempted') ||
			attr(form, 'data-ran-booster-release-install-failed') === '1'
		),
	};

	const channel = () =>
		$(setup, '[data-ran-booster-release-channel]:checked')?.value ===
		'prerelease'
			? 'prerelease'
			: 'stable';
	const provider = () => readField(form, 'ran_booster[provider]');
	const policyEl = () =>
		$(
			form,
			'.ran-booster-deployment-policy-input, [name="ran_booster[deployment_policy]"]'
		) || form.elements?.namedItem?.('ran_booster[deployment_policy]');
	const connectOpt = () => connectSel?.selectedOptions?.[0] || null;
	const relSelect = () => $(setup, '[data-ran-booster-release-select]');
	const relOpt = () => {
		const sel = relSelect();
		return (
			sel?.selectedOptions?.[0] ||
			Array.from(sel?.options || sel?.children || []).find(
				(o) => String(o.value) === sel?.value
			) ||
			null
		);
	};
	const candKey = () =>
		[
			provider(),
			readField(form, 'ran_booster[repository]').trim(),
			readField(form, 'ran_booster[credential_id]'),
			channel(),
		].join('\n');
	const setBranchOff = (off) => {
		if (brInput && 'disabled' in brInput) {
			brInput.disabled = Boolean(off);
		}
	};
	const emitSummary = () =>
		typeof window.CustomEvent === 'function' &&
		form.dispatchEvent?.(
			new window.CustomEvent('ran-booster:install-summary-sync', {
				bubbles: true,
				detail: {
					channel: channel(),
					version: attr(relOpt(), 'data-release-version'),
				},
			})
		);
	const updateImmutability = () =>
		syncImmutability(
			form,
			relRadio.checked === true,
			relOpt(),
			policyEl(),
			provider(),
			shared
		);
	const syncChannelBadge = () => {
		const input = $(setup, '[data-ran-booster-release-channel]');
		if (input) {
			shared.syncPreviewToggleBadge?.(input, channel() === 'prerelease');
		}
	};
	const setLiveStatus = (text) => {
		const live = $(form, '[data-ran-booster-submit-busy-status]');
		if (live) {
			live.textContent = text;
		}
	};
	const setBlocked = (blocked) => {
		form.setAttribute?.(
			'data-ran-booster-release-install-blocked',
			blocked || st.installing ? '1' : '0'
		);
		form.setAttribute?.(
			'data-ran-booster-release-install-in-flight',
			st.installing ? '1' : '0'
		);
		emitSummary();
		if (st.installing) {
			actions
				?.querySelectorAll?.('button[type="submit"]')
				?.forEach((b) => {
					b.disabled = true;
				});
		}
	};
	const setBusy = (btn, label) => {
		if (!st.savedBtns) {
			st.savedBtns = Array.from(
				actions?.querySelectorAll?.('button[type="submit"]') || []
			).map((b) => [b, b.disabled, b.textContent]);
			st.busyBtn = btn;
		}
		st.savedBtns.forEach(([b]) => {
			b.disabled = true;
			if (b === st.busyBtn) {
				b.textContent = label;
				b.setAttribute?.('aria-busy', 'true');
				b.classList?.add(...BUSY_CLS);
			}
		});
		setLiveStatus(label);
		window.ranBoosterAnnounce?.(label, 'polite');
	};
	const restoreBusy = (force = false) => {
		if (st.installing && !force) {
			return;
		}
		st.savedBtns?.forEach(([b, dis, text]) => {
			b.textContent = text;
			b.disabled = dis;
			b.removeAttribute?.('aria-busy');
			b.classList?.remove(...BUSY_CLS);
		});
		setLiveStatus('');
		st.savedBtns = null;
		st.busyBtn = null;
		st.inspecting = false;
		if (force) {
			st.installing = false;
			form.setAttribute?.(
				'data-ran-booster-release-install-in-flight',
				'0'
			);
		}
	};
	const cancelInspect = () => {
		st.inspectSeq += 1;
		st.cancelYield?.();
		if (st.inspecting && !st.installing) {
			restoreBusy();
		}
	};
	const clearErrors = (withField = false) => {
		setErrorNotice(form, shared, '');
		if (!withField) {
			return;
		}
		const err = $(setup, '[data-ran-booster-release-field-error]');
		hide(err);
		hide($(setup, '[data-ran-booster-release-field-actions]'));
		const sel = relSelect();
		sel?.removeAttribute?.('aria-invalid');
		shared.updateDescribedBy?.(sel, err?.id, false);
	};
	const setCardState = (cardState) => {
		const dis = ['unsupported', 'subdirectory', 'no_releases'].includes(
			cardState
		);
		const chk = cardState === 'checking';
		[
			['is-disabled', dis],
			['is-checking', chk],
			['ran-booster-enhanced-mutation__submitter--busy', chk],
			['ran-booster-update-is-active', chk],
			['is-available', cardState === 'available'],
			['is-unavailable', cardState === 'unavailable' || dis],
		].forEach(([cls, on]) => relCard.classList?.toggle?.(cls, on));
		relRadio.disabled =
			cardState === 'waiting' ||
			attr(form, 'data-ran-booster-package-mutation-available') === '0';
		if (dis) {
			relRadio.setAttribute?.('aria-disabled', 'true');
		} else {
			relRadio.removeAttribute?.('aria-disabled');
		}
		relRadio.setAttribute?.('aria-busy', String(chk));
		setup.classList?.toggle?.('is-checking', chk);
		setup.setAttribute?.('aria-busy', String(chk));
		const meta = $(relCard, '[data-ran-booster-source-meta]');
		shared.updateDescribedBy?.(
			relRadio,
			meta?.id,
			Boolean(meta && !meta.hidden && meta.textContent?.trim())
		);
	};
	const pickSource = (src, focus = false) => {
		const target = src === 'release_asset' ? relRadio : brRadio;
		if (
			!target ||
			target.checked === true ||
			attr(target, 'aria-disabled') === 'true'
		) {
			return;
		}
		st.programmatic = true;
		try {
			if (focus) {
				target.focus?.();
			}
			target.click?.();
		} finally {
			st.programmatic = false;
		}
	};
	const uncertainMsg = (connecting) =>
		connecting
			? __(
					'Could not confirm whether the connection completed. Files may already have been changed. Reload the page or check Installed Packages before trying again.',
					'ran-booster'
				)
			: __(
					'Could not confirm whether the installation completed. Files may already have been changed. Reload the page or check Installed Packages before trying again.',
					'ran-booster'
				);
	const abortDiscovery = () => {
		window.clearTimeout(st.timer);
		st.timer = null;
		st.pendingDisc = null;
		st.activeDisc = null;
		window.htmx?.trigger?.(setup, 'htmx:abort');
		const sel = relSelect();
		if (sel) {
			sel.disabled = false;
			sel.removeAttribute?.('aria-busy');
		}
	};
	const clearCandidates = (desc) => {
		st.loadedKey = '';
		hide($(setup, '[data-ran-booster-release-candidates]'));
		const sel = relSelect();
		if (sel) {
			sel.disabled = false;
			sel.removeAttribute?.('aria-busy');
			sel.replaceChildren();
		}
		const descEl = $(relCard, '[data-ran-booster-source-description]');
		if (descEl) {
			descEl.textContent = desc;
		}
		const meta = $(relCard, '[data-ran-booster-source-meta]');
		if (meta) {
			meta.textContent = '';
			meta.hidden = true;
		}
	};
	const resetLocal = (cardState, desc) => {
		abortDiscovery();
		setBranchOff(false);
		clearErrors(true);
		clearCandidates(desc);
		hide($(setup, '[data-ran-booster-release-status-inner]'));
		const badge = $(relCard, '[data-ran-booster-source-badge]');
		badge?.replaceChildren?.();
		hide(badge);
		if (cardState === 'waiting') {
			st.userPicked = false;
			st.userSelectedReleaseId = '';
			[
				[relRadio, relCard],
				[brRadio, brCard],
			].forEach(([radio, card]) => {
				radio.classList?.remove?.('is-selected');
				card.classList?.remove?.('is-selected');
				radio.checked = false;
			});
		}
		setCardState(cardState);
		setBlocked(false);
		syncBranchDesc(form, brCard, staticBrDesc);
		updateImmutability();
	};
	const forceBranch = (cardState, desc) => {
		const need = relRadio.checked === true || brRadio.checked !== true;
		resetLocal(cardState, desc);
		if (need) {
			pickSource('branch');
		}
	};
	const applyUnavailable = () => {
		const tpl = $(setup, '#ran-booster-prospective-unavailable-template');
		clearCandidates(
			attr(tpl, 'data-card-description') ||
				__(
					'Published releases could not be checked right now.',
					'ran-booster'
				)
		);
		const clone = tpl?.content?.cloneNode?.(true);
		const statusHost = $(setup, '[data-ran-booster-release-status]');
		const badge = $(relCard, '[data-ran-booster-source-badge]');
		if (clone && statusHost) {
			const tplBadge = $(clone, '[data-ran-booster-unavailable-badge]');
			if (badge && tplBadge) {
				badge.replaceChildren(...Array.from(tplBadge.childNodes));
				badge.hidden = false;
			}
			tplBadge?.remove();
			hide(
				$(clone, '[data-ran-booster-release-status-inner]'),
				relRadio.checked !== true
			);
			statusHost.replaceChildren(clone);
		}
		setCardState('unavailable');
	};
	const finishDiscovery = (cur, swapped) => {
		const listState = swapped
			? attr(
					$(setup, '[data-ran-booster-prospective-list-fragment]'),
					'data-state'
				) || 'unavailable'
			: 'unavailable';
		if (listState === 'unsupported_provider') {
			forceBranch(
				'unsupported',
				$(relCard, '[data-ran-booster-source-description]')
					?.textContent ||
					__('Not available for this Git provider.', 'ran-booster')
			);
			return;
		}
		if (listState === 'available' && relOpt()) {
			if (
				st.userSelectedReleaseId &&
				String(relOpt()?.value || '') !== st.userSelectedReleaseId
			) {
				st.userSelectedReleaseId = '';
			}
			st.loadedKey = candKey();
			clearErrors();
			setCardState('available');
			setBlocked(false);
			if (cur.autoSelect && !st.userPicked) {
				pickSource('release_asset');
			}
			updateImmutability();
			emitSummary();
			if (cur.focusRetry) {
				relSelect()?.focus?.();
			}
			return;
		}
		st.loadedKey = '';
		if (!swapped) {
			applyUnavailable();
		} else {
			setCardState(
				listState === 'no_releases' ? 'no_releases' : 'unavailable'
			);
		}
		if (
			cur.autoSelect ||
			(listState === 'no_releases' && relRadio.checked === true) ||
			(!relRadio.checked && !brRadio.checked)
		) {
			pickSource('branch');
		}
		setBlocked(listState === 'no_releases' || relRadio.checked === true);
		updateImmutability();
		if (cur.focusRetry) {
			const retry = $(setup, '#ran-booster-prospective-retry');
			if (retry && !retry.hidden) {
				retry.focus?.();
			}
		}
	};
	const runDiscovery = (autoSelect = false, focusRetry = false) => {
		if (
			attr(form, 'data-ran-booster-repository-found') !== '1' ||
			!readField(form, 'ran_booster[repository]').trim()
		) {
			resetLocal('waiting', staticRelDesc);
			return;
		}
		if (readField(form, 'ran_booster[subdirectory]').trim()) {
			forceBranch(
				'subdirectory',
				__('Requires the repository root.', 'ran-booster')
			);
			return;
		}
		if (!supported.has(provider())) {
			forceBranch(
				'unsupported',
				__('Not available for this Git provider.', 'ran-booster')
			);
			return;
		}
		const cands = $(setup, '[data-ran-booster-release-candidates]');
		if (!cands || typeof window.htmx?.trigger !== 'function') {
			return;
		}
		const sel = relSelect();
		const selectedId = st.userSelectedReleaseId;
		if (sel && !cands.hidden) {
			sel.disabled = true;
			sel.setAttribute?.('aria-busy', 'true');
		}
		const meta = $(relCard, '[data-ran-booster-source-meta]');
		if (meta) {
			meta.textContent = __('Checking releases…', 'ran-booster');
			meta.hidden = false;
		}
		window.ranBoosterAnnounce?.(
			__('Checking published releases…', 'ran-booster'),
			'polite'
		);
		setCardState('checking');
		if (relRadio.checked === true) {
			setBlocked(true);
		}
		st.pendingDisc = { autoSelect, focusRetry, selectedId };
		window.htmx.trigger(setup, 'ran-booster:prospective-discover');
	};
	const scheduleDiscovery = (
		autoSelect = false,
		immediate = false,
		focusRetry = false
	) => {
		window.clearTimeout(st.timer);
		st.timer = null;
		syncBranchDesc(form, brCard, staticBrDesc);
		updateImmutability();
		if (immediate) {
			runDiscovery(autoSelect, focusRetry);
		} else {
			st.timer = window.setTimeout(() => {
				st.timer = null;
				runDiscovery(autoSelect, focusRetry);
			}, 100);
		}
	};

	const submitInstall = (extra) => {
		const url = shared.sameOriginPostUrl?.(cfg.adminPostUrl);
		if (!url || typeof window.htmx?.ajax !== 'function') {
			restoreBusy(true);
			setErrorNotice(form, shared, uncertainMsg(false), '', true);
			return;
		}
		st.inspecting = false;
		st.installing = true;
		setBlocked(true);
		const src = document.createElement('div');
		src.hidden = true;
		src.setAttribute?.('data-ran-booster-suppresses-leave-guard', '');
		(
			$(document, '[data-ran-booster-connect-release-dialog-host]') ||
			document.body ||
			document.documentElement
		)?.append?.(src);
		const end = (showErr) => {
			src.remove?.();
			st.redirecting = false;
			restoreBusy(true);
			setBlocked(false);
			if (showErr) {
				setErrorNotice(form, shared, uncertainMsg(false), '', true);
			}
		};
		const fail = watchInstall(
			src,
			() => {
				st.redirecting = true;
			},
			() => end(true),
			() => end(false)
		);
		window.htmx
			.ajax('POST', url, {
				source: src,
				target: src,
				swap: 'none',
				values: buildParams(
					form,
					cfg.type,
					channel(),
					cfg.actions.install,
					extra
				),
			})
			?.catch?.(fail);
	};
	const openConnect = (submitter, fragment) => {
		let submitting = false;
		const dlg = shared.openFragmentDialog?.(
			submitter || form,
			$(document, '[data-ran-booster-connect-release-dialog-host]'),
			fragment,
			{
				className: 'ran-booster-connect-release-confirmation-dialog',
				canClose: () => !submitting,
				onClose() {
					if (st.dialog === dlg?.handle) {
						st.dialog = null;
					}
					if (!submitting) {
						submitter?.focus?.();
					}
				},
			}
		);
		if (!dlg) {
			setErrorNotice(
				form,
				shared,
				__(
					'The confirmation dialog could not be opened. Reload the page and try again. No files were changed.',
					'ran-booster'
				)
			);
			return;
		}
		st.dialog = dlg.handle;
		const cForm = $(dlg.body, '[data-ran-booster-connect-release-form]');
		const boxes = Array.from(
			dlg.body.querySelectorAll?.(
				'[data-ran-booster-connect-release-consent]'
			) || []
		);
		const confirmBtn = $(
			dlg.footer,
			'[data-ran-booster-connect-release-confirm]'
		);
		const cancelBtn = $(
			dlg.footer,
			'[data-ran-booster-switch-dialog-cancel]'
		);
		const origLabel = confirmBtn?.textContent || '';
		const syncBoxes = () => {
			if (confirmBtn) {
				confirmBtn.disabled = !boxes.every((b) => b.checked);
			}
		};
		const setDialogBusy = (busy) => {
			submitting = busy;
			const label = busy ? __('Connecting…', 'ran-booster') : '';
			setLiveStatus(label);
			if (confirmBtn) {
				confirmBtn.textContent = busy ? label : origLabel;
				if (busy) {
					confirmBtn.disabled = true;
					confirmBtn.setAttribute?.('aria-busy', 'true');
				} else {
					confirmBtn.removeAttribute?.('aria-busy');
					syncBoxes();
				}
			}
			if (cancelBtn) {
				cancelBtn.disabled = busy;
			}
			if (busy) {
				window.ranBoosterAnnounce?.(label, 'polite');
			}
		};
		syncBoxes();
		boxes.forEach((b) => b.addEventListener('change', syncBoxes));
		if (!cForm) {
			return;
		}
		window.htmx?.process?.(cForm);
		cForm.addEventListener('htmx:beforeRequest', () => setDialogBusy(true));
		watchInstall(
			cForm,
			() => {
				st.redirecting = true;
			},
			() => {
				submitting = true;
				st.redirecting = false;
				setLiveStatus('');
				dlg.handle.teardown();
				st.dialog = null;
				setErrorNotice(form, shared, uncertainMsg(true), '', true);
			},
			() => {
				st.redirecting = false;
				setDialogBusy(false);
			}
		);
	};

	const handleSubmit = async (ev) => {
		if (relRadio.checked !== true) {
			return;
		}
		ev.preventDefault();
		ev.stopImmediatePropagation?.();
		if (st.inspecting || st.installing) {
			return;
		}
		const opt = relOpt();
		if (!opt?.value) {
			setErrorNotice(
				form,
				shared,
				__('Choose a release before installing.', 'ran-booster')
			);
			return;
		}
		const btn =
			ev.submitter || st.lastBtn || $(actions, 'button[type="submit"]');
		const connecting = Boolean(connectOpt()?.value);
		const another =
			!connecting &&
			attr(btn, 'name') === 'ran_booster[install_another]' &&
			btn?.value === '1';
		const relId = String(opt.value);
		const relTag = attr(opt, 'data-release-tag');
		clearErrors(true);
		st.inspecting = true;
		const policy = String(policyEl()?.value ?? 'manual').trim();
		const oneShotNonce =
			!connecting &&
			oneShot.has(provider()) &&
			cfg.nonces?.installOneShot &&
			Object.hasOwn(cfg.nonces.installOneShot, policy)
				? String(cfg.nonces.installOneShot[policy] || '')
				: '';
		const seq = ++st.inspectSeq;
		const stillMatches = () => {
			const cur = relOpt();
			return (
				form.isConnected !== false &&
				relRadio.checked === true &&
				seq === st.inspectSeq &&
				Boolean(cur) &&
				String(cur.value) === relId &&
				attr(cur, 'data-release-tag') === relTag
			);
		};
		if (oneShotNonce) {
			setBusy(btn, __('Installing…', 'ran-booster'));
			await new Promise((resolve) => {
				const t = (window.setTimeout || setTimeout)(resolve, 0);
				st.cancelYield = () => {
					(window.clearTimeout || clearTimeout)(t);
					resolve();
				};
			});
			st.cancelYield = null;
			if (!stillMatches() || !st.inspecting) {
				restoreBusy();
				return;
			}
			submitInstall({
				ran_booster_release_install_mode: 'one_shot',
				ran_booster_release_install_nonce: oneShotNonce,
				release_id: relId,
				release_tag: relTag,
				release_artifact_identity: attr(opt, 'data-artifact-identity'),
				release_artifact_sha256: attr(opt, 'data-artifact-sha256'),
				release_listing_proof: attr(opt, 'data-listing-proof'),
				ran_booster_release_install_another: another ? '1' : '',
			});
			return;
		}
		setBusy(btn, __('Checking release…', 'ran-booster'));
		const provSel = $(form, '.ran-booster-provider-input');
		const provOpt =
			provSel?.selectedOptions?.[0] ||
			provSel?.options?.[provSel.selectedIndex] ||
			null;
		const res = await shared.postHtmxFragment(
			cfg.ajaxUrl,
			buildParams(form, cfg.type, channel(), cfg.actions.inspect, {
				_wpnonce: cfg.nonces.inspect,
				release_id: relId,
				release_tag: relTag,
				release_version: attr(opt, 'data-release-version').trim(),
				connect_package_name:
					connectOpt()?.textContent?.trim() ||
					connectOpt()?.value ||
					'',
				connect_provider_label: (
					attr(provOpt, 'data-label') ||
					provOpt?.textContent ||
					''
				).trim(),
				connect_working_copy_marker:
					attr(connectOpt(), 'data-working-copy') || '.git',
			}),
			'[data-ran-booster-prospective-inspect-fragment]',
			'data-ran-booster-prospective-inspect-fragment'
		);
		if (!stillMatches()) {
			restoreBusy();
			return;
		}
		const frag = res.ok ? res.fragment : null;
		const state = attr(frag, 'data-state') || 'notice_error';
		const fp = attr(frag, 'data-fingerprint');
		const nonce = attr(frag, 'data-install-nonce');
		if (
			state === 'ready' &&
			attr(frag, 'data-release-id') === relId &&
			attr(frag, 'data-release-tag') === relTag &&
			/^v2:[a-f0-9]{64}$/.test(fp) &&
			nonce
		) {
			if (connecting) {
				restoreBusy();
				openConnect(btn, frag);
			} else {
				setBusy(btn, __('Installing…', 'ran-booster'));
				submitInstall({
					release_id: relId,
					release_tag: relTag,
					release_fingerprint: fp,
					ran_booster_release_install_nonce: nonce,
					ran_booster_release_install_another: another ? '1' : '',
				});
			}
			return;
		}
		restoreBusy();
		if (state === 'field_error' && frag) {
			showFieldError(setup, shared, frag);
			return;
		}
		setErrorNotice(
			form,
			shared,
			$(frag, '[data-ran-booster-prospective-error-html]'),
			shared.htmxFragmentError?.(
				res.status,
				__(
					'The selected release could not be checked. Try again or choose another release.',
					'ran-booster'
				)
			)
		);
	};

	const onSetup = (name, fn) =>
		setup.addEventListener(name, (ev) => {
			if ((ev.detail?.elt || ev.target) === setup) {
				fn(ev);
			}
		});
	onSetup('htmx:configRequest', (ev) => {
		const ajaxPath = shared.sameOriginPostUrl?.(cfg.ajaxUrl);
		if (ajaxPath) {
			ev.detail.path = ajaxPath;
		}
		const pending = st.pendingDisc || {};
		Object.assign(
			ev.detail.parameters,
			buildParams(form, cfg.type, channel(), cfg.actions.listCandidates, {
				_wpnonce: cfg.nonces.listCandidates,
				connecting: connectOpt()?.value ? '1' : '0',
				release_selected: relRadio.checked === true ? '1' : '0',
				...(pending.selectedId
					? { ran_booster_release_candidate: pending.selectedId }
					: {}),
			})
		);
	});
	onSetup('htmx:beforeRequest', (ev) => {
		const pending = st.pendingDisc || {};
		st.pendingDisc = null;
		st.activeDisc = {
			xhr: ev.detail?.xhr,
			autoSelect: Boolean(pending.autoSelect),
			focusRetry: Boolean(pending.focusRetry),
			swapped: false,
		};
	});
	setup.addEventListener('htmx:beforeSwap', (ev) => {
		const active = st.activeDisc;
		if (!active || ev.detail?.xhr !== active.xhr) {
			ev.detail.shouldSwap = false;
			ev.detail.isError = false;
			return;
		}
		const code = Number(ev.detail?.xhr?.status || 0);
		const allow =
			code >= 200 &&
			code < 300 &&
			String(ev.detail?.serverResponse || '').includes(
				'data-ran-booster-prospective-list-fragment'
			);
		ev.detail.shouldSwap = allow;
		ev.detail.isError = false;
		active.swapped = allow;
	});
	onSetup('htmx:sendAbort', (ev) => {
		if (st.activeDisc && ev.detail?.xhr === st.activeDisc.xhr) {
			st.activeDisc = null;
		}
	});
	const onDiscoveryEnd = (ev) => {
		if (!st.activeDisc || ev.detail?.xhr !== st.activeDisc.xhr) {
			return;
		}
		const cur = st.activeDisc;
		st.activeDisc = null;
		finishDiscovery(cur, ev.type === 'htmx:afterOnLoad' && cur.swapped);
	};
	['htmx:afterOnLoad', 'htmx:sendError', 'htmx:timeout'].forEach((n) =>
		onSetup(n, onDiscoveryEnd)
	);

	const ac =
		typeof window.AbortController === 'function'
			? new window.AbortController()
			: null;
	const nav =
		form.ownerDocument?.defaultView?.navigation || window.navigation;
	const resetTransient = (bump = false) => {
		if (bump) {
			cancelInspect();
		}
		st.dialog?.teardown?.();
		st.dialog = null;
		st.redirecting = false;
		restoreBusy(true);
		setBlocked(relRadio.checked === true && !relOpt());
	};
	const cleanup = () => {
		abortDiscovery();
		resetTransient(true);
		setBranchOff(false);
		if (ac) {
			ac.abort();
		} else {
			document.removeEventListener(
				'ran-booster:repository-context-changed',
				onRepoContext
			);
			window.removeEventListener?.('pageshow', onPageShow);
		}
		nav?.removeEventListener?.('navigateerror', onNavError);
		if (activeCleanup === cleanup) {
			activeCleanup = null;
		}
	};
	function onNavError() {
		if (form.isConnected === false) {
			cleanup();
		} else if (st.redirecting) {
			resetTransient();
		}
	}
	function onPageShow(ev) {
		if (ev?.persisted) {
			if (form.isConnected === false) {
				cleanup();
			} else {
				resetTransient(true);
			}
		}
	}
	function onRepoContext(ev) {
		if (form.isConnected === false) {
			cleanup();
		} else if ((ev?.detail?.reason || '') === 'branch') {
			syncBranchDesc(form, brCard, staticBrDesc);
		} else if (
			ev?.detail?.found === true ||
			attr(form, 'data-ran-booster-repository-found') === '1'
		) {
			cancelInspect();
			st.userPicked = false;
			st.userSelectedReleaseId = '';
			scheduleDiscovery(true);
		} else {
			cancelInspect();
			st.userSelectedReleaseId = '';
			resetLocal('waiting', staticRelDesc);
		}
	}
	activeCleanup = cleanup;
	const sig = ac ? { signal: ac.signal } : undefined;
	document.addEventListener(
		'ran-booster:repository-context-changed',
		onRepoContext,
		sig
	);
	window.addEventListener?.('pageshow', onPageShow, sig);
	nav?.addEventListener?.('navigateerror', onNavError, sig);

	actions?.addEventListener('click', (ev) => {
		const btn = ev.target?.closest?.('button[type="submit"]');
		if (btn) {
			st.lastBtn = btn;
		}
	});
	setup.addEventListener('click', (ev) => {
		if (
			ev.target?.closest?.(
				'[data-ran-booster-release-switch-branch], [data-ran-booster-release-field-switch-branch]'
			)
		) {
			clearErrors(true);
			pickSource('branch', true);
		} else if (ev.target?.closest?.('[data-ran-booster-release-retry]')) {
			scheduleDiscovery(false, true, true);
		}
	});
	form.addEventListener('submit', handleSubmit);
	form.addEventListener('ran-booster:package-source-changed', (ev) => {
		const src = ev.detail?.source;
		if (src === 'release_asset') {
			if (attr(relRadio, 'aria-disabled') === 'true') {
				return;
			}
			if (!st.programmatic) {
				st.userPicked = true;
			}
			setBranchOff(true);
			clearErrors();
			updateImmutability();
			if (relOpt() && st.loadedKey === candKey()) {
				setBlocked(false);
				emitSummary();
			} else {
				setBlocked(true);
				scheduleDiscovery(false, true);
			}
		} else if (src === 'branch') {
			if (!st.programmatic) {
				st.userPicked = true;
			}
			setBranchOff(false);
			abortDiscovery();
			cancelInspect();
			if (setup.classList?.contains?.('is-checking')) {
				setCardState(relOpt() ? 'available' : 'unavailable');
			}
			clearErrors(true);
			setBlocked(false);
			syncBranchDesc(form, brCard, staticBrDesc);
			updateImmutability();
		}
	});
	const onFieldChange = (ev) => {
		const t = ev.target;
		if (t?.matches?.('[data-ran-booster-release-select]')) {
			cancelInspect();
			const opt = relOpt();
			st.userSelectedReleaseId = String(opt?.value || '');
			const desc = attr(opt, 'data-card-description');
			const descEl = $(relCard, '[data-ran-booster-source-description]');
			if (descEl && desc) {
				descEl.textContent = desc;
			}
			clearErrors(true);
			setBlocked(!opt);
			updateImmutability();
		} else if (t?.matches?.('[data-ran-booster-release-channel]')) {
			cancelInspect();
			syncChannelBadge();
			scheduleDiscovery(false);
		} else if (
			t?.matches?.(
				'.ran-booster-deployment-policy-input, [name="ran_booster[deployment_policy]"]'
			)
		) {
			cancelInspect();
			updateImmutability();
		} else if (t?.matches?.('.ran-booster-branch-input')) {
			syncBranchDesc(form, brCard, staticBrDesc);
		} else if (
			t?.matches?.(
				'[name="ran_booster[subdirectory]"], .ran-booster-provider-input, .ran-booster-credential-input, .ran-booster-repository-input'
			)
		) {
			cancelInspect();
			st.userSelectedReleaseId = '';
			scheduleDiscovery(false);
		}
	};
	form.addEventListener('input', onFieldChange);
	form.addEventListener('change', onFieldChange);
	form.addEventListener('reset', () =>
		(window.setTimeout || setTimeout)(syncChannelBadge, 0)
	);
	connectSel?.addEventListener('change', () => {
		cancelInspect();
		clearErrors(true);
		emitSummary();
	});

	if (
		attr(form, 'data-ran-booster-return-release-channel') === 'prerelease'
	) {
		const input = $(setup, '[data-ran-booster-release-channel]');
		if (input && !input.checked) {
			input.checked = true;
			syncChannelBadge();
			if (typeof CustomEvent === 'function') {
				input.dispatchEvent?.(
					new CustomEvent('ran-booster:ui-switch-update', {
						bubbles: true,
					})
				);
			}
		}
	}
	if (attr(form, 'data-ran-booster-repository-found') === '1') {
		scheduleDiscovery(!st.userPicked);
	} else {
		resetLocal('waiting', staticRelDesc);
	}
	setBranchOff(relRadio.checked === true);
	syncChannelBadge();
	syncBranchDesc(form, brCard, staticBrDesc);
}

if (!boundDocs.has(document)) {
	boundDocs.add(document);
	const onSwap = (ev) => {
		const ids = [ev.detail?.target?.id, ev.detail?.elt?.id];
		if (
			ids.includes('wpbody-content') ||
			ids.includes('ran-booster-package-create-region')
		) {
			initCreateReleases();
		}
	};
	document.addEventListener('htmx:afterSwap', onSwap);
	document.addEventListener('htmx:afterSettle', onSwap);
	document.addEventListener('htmx:historyRestore', initCreateReleases);
}

initCreateReleases();
