/**
 * Managed release management client for package Edit and Switch screens (#2891).
 * Coordinates declarative HTMX managed release browsing, channel ask-first switches,
 * readiness disclosure persistence, sibling-lock sync, and Branch/Releases switch wizards
 * using shared helpers from `window.ranBoosterReleaseShared`.
 */
(() => {
	'use strict';

	const {
		htmxFragmentError,
		isDisclosureOpen,
		openFragmentDialog,
		postHtmxFragment,
		replaceWithFragmentChildren,
		setDisclosureOpen,
		syncPreviewToggleBadge,
		updateDescribedBy,
	} = window.ranBoosterReleaseShared || {};

	const $ = (root, sel) => root?.querySelector?.(sel) || null;
	const $$ = (root, sel) => Array.from(root?.querySelectorAll?.(sel) || []);
	const byId = (id) => document.getElementById?.(id) || null;
	const attr = (el, name) => el?.getAttribute?.(name) || '';
	const listen = (name, fn, cap) => document.addEventListener(name, fn, cap);
	const { __ = (text) => text, sprintf = (value) => value } =
		(typeof wp !== 'undefined' && wp?.i18n) || {};

	const managedBrowsers = new WeakSet();
	const readinessHosts = new WeakSet();
	const channelForms = new WeakSet();
	const returnPanels = new WeakSet();
	const releasePanels = new WeakSet();
	const boundDocs = new WeakSet();
	const lockedControls = new WeakMap();
	const busyButtons = new WeakMap();
	const managedFocusHeld = new WeakSet();
	const directPreflightSeq = new WeakMap();
	const boundReturnCancels = new WeakSet();

	const BUSY_CLS = [
		'ran-booster-enhanced-mutation__submitter--busy',
		'ran-booster-update-is-active',
	];
	const READINESS_PREFIX = 'ran-booster:readiness-open:';
	const SAVE_SEL =
		'#ran-booster-package-settings-save, [data-ran-booster-package-settings-save]';
	const RESULT_PARAMS = [
		'ran_booster_release_result',
		'ran_booster_release_success',
		'ran_booster_release_type',
		'ran_booster_release_package',
		'ran_booster_release_channel',
		'ran_booster_release_reason',
		'ran_booster_release_detail',
		'ran_booster_release_result_nonce',
	];
	const DIRECT_FIELDS = [
		'ran_booster[confirm_branch_switch]',
		'ran_booster[confirmed_branch]',
		'ran_booster[confirmed_commit]',
		'ran_booster[confirmed_subdirectory]',
		'ran_booster[confirmed_branch_switch_nonce]',
	];

	let lastDialogTrigger = null;
	let redirectingChannelForm = null;
	let pendingCheckFocus = null;
	let pendingCheckFocusInPanel = false;
	let activeReturnHandle = null;
	let switchPreflightToken = 0;
	let activeSwitchPreflightToken = 0;
	let returnPreflightToken = 0;
	let activeReturnPreflightToken = 0;

	const channelFormFrom = (elt) =>
		elt?.matches?.('form.ran-booster-release-channel-form')
			? elt
			: elt?.closest?.('form.ran-booster-release-channel-form') || null;
	const isBodyElt = (elt) =>
		!elt || elt === document.body || elt.tagName === 'BODY';
	const isStalePicker = (panel) =>
		panel?.isConnected === false ||
		panel?.dataset?.ranBoosterSwitchReleasesHasKept !== '1' ||
		attr(panel, 'aria-busy') === 'true';

	function setTriggerBusy(btn, busy, statusHost = null, others = []) {
		if (!btn) {
			return;
		}
		if (busy) {
			if (busyButtons.has(btn)) {
				return;
			}
			const label = attr(btn, 'data-ran-booster-busy-label');
			const rec = {
				nodes: label && btn.childNodes ? [...btn.childNodes] : null,
				text: label ? btn.textContent : null,
				minW: btn.style?.minInlineSize ?? '',
				ariaBusy: btn.getAttribute?.('aria-busy') ?? null,
				ariaDis: btn.getAttribute?.('aria-disabled') ?? null,
				statusHost,
				others: others
					.filter(Boolean)
					.map((el) => ({ el, dis: Boolean(el.disabled) })),
			};
			busyButtons.set(btn, rec);
			if (label) {
				const w = btn.getBoundingClientRect?.()?.width;
				if (w > 0 && btn.style) {
					btn.style.minInlineSize = `${w}px`;
				}
				const span = document.createElement?.('span');
				if (span) {
					span.setAttribute('data-ran-booster-submit-busy-label', '');
					span.textContent = label;
					btn.replaceChildren?.(span);
				} else {
					btn.textContent = label;
				}
			}
			btn.setAttribute?.('aria-busy', 'true');
			btn.setAttribute?.('aria-disabled', 'true');
			btn.classList?.add?.(...BUSY_CLS);
			rec.others.forEach(({ el }) => (el.disabled = true));
			if (statusHost) {
				statusHost.textContent =
					attr(btn, 'data-ran-booster-busy-message') || label;
			}
			return;
		}
		const rec = busyButtons.get(btn);
		if (!rec) {
			return;
		}
		busyButtons.delete(btn);
		if (rec.nodes && btn.replaceChildren) {
			btn.replaceChildren(...rec.nodes);
		} else if (rec.text !== null) {
			btn.textContent = rec.text;
		}
		if (btn.style) {
			btn.style.minInlineSize = rec.minW;
		}
		const restoreAttr = (name, val) =>
			val === null
				? btn.removeAttribute?.(name)
				: btn.setAttribute?.(name, val);
		restoreAttr('aria-busy', rec.ariaBusy);
		restoreAttr('aria-disabled', rec.ariaDis);
		btn.classList?.remove?.(...BUSY_CLS);
		rec.others.forEach(({ el, dis }) => (el.disabled = dis));
		if (rec.statusHost) {
			rec.statusHost.textContent = '';
		}
	}

	function showPackageMutationError(message) {
		const region = byId('ran-booster-package-mutation-error');
		if (!region || !message) {
			return;
		}
		window.ranBoosterNotice?.setIntent?.(region, 'error');
		const primary = $(region, '[data-ran-booster-ui-notice-primary]');
		if (primary) {
			primary.textContent = message;
		} else {
			region.textContent = message;
		}
		region.hidden = false;
		if (!region.hasAttribute?.('tabindex')) {
			region.setAttribute?.('tabindex', '-1');
		}
		region.focus?.({ preventScroll: true });
		window.ranBoosterAnnounce?.(message, 'assertive', region);
	}

	function createInlineAlertNotice(message, attrName = '') {
		const created =
			typeof window.ranBoosterNotice?.create === 'function'
				? window.ranBoosterNotice.create('error')
				: null;
		const host = created?.host || document.createElement('div');
		host.setAttribute('role', 'alert');
		if (attrName) {
			host.setAttribute(attrName, '');
		}
		const p = document.createElement('p');
		p.textContent = message;
		(created?.content || host).appendChild(p);
		return host;
	}

	function restorePanelFocus(
		panel,
		getTarget,
		wasInPanel = false,
		requireLost = false
	) {
		if (!panel) {
			return;
		}
		const doc = panel.ownerDocument || document;
		const active = doc?.activeElement;
		const lost =
			!active || active === doc?.body || active === doc?.documentElement;
		if (
			requireLost
				? !wasInPanel || !lost
				: !lost && !wasInPanel && !(active && panel.contains?.(active))
		) {
			return;
		}
		getTarget?.()?.focus?.({ preventScroll: true });
	}

	const fallbackDetails = (host) =>
		Array.from(host?.children || []).find(
			(c) => c?.tagName === 'DETAILS'
		) ||
		$$(host, 'details[data-ran-booster-ui-disclosure-fallback]').find(
			(el) => el.closest?.('[data-ran-booster-ui-disclosure]') === host
		) ||
		null;

	const disclosureTrigger = (host) =>
		$$(host, '[aria-expanded]').find(
			(el) => el.closest?.('[data-ran-booster-ui-disclosure]') === host
		) || null;

	const isHostOpen = (scope, name) =>
		isDisclosureOpen?.(
			$(scope, `[data-ran-booster-ui-disclosure="${name}"]`)
		) ?? false;

	function watchSwitchDisclosure(host, onToggle) {
		const syncDisabled = () => {
			if (attr(host, 'data-ran-booster-disclosure-disabled') !== 'true') {
				return;
			}
			const describedBy = attr(
				host,
				'data-ran-booster-disclosure-describedby'
			);
			const details = fallbackDetails(host);
			if (details) {
				details.open = false;
				details.removeAttribute?.('open');
			}
			[$(details, 'summary'), disclosureTrigger(host)]
				.filter(Boolean)
				.forEach((trig) => {
					trig.setAttribute('aria-disabled', 'true');
					if (describedBy) {
						trig.setAttribute('aria-describedby', describedBy);
					}
				});
		};
		if (attr(host, 'data-ran-booster-disclosure-disabled') === 'true') {
			const block = (ev) => {
				const trig = ev.target?.closest?.('summary, [aria-expanded]');
				if (
					!trig ||
					!host.contains(trig) ||
					(ev.type === 'keydown' &&
						!['Enter', ' ', 'Spacebar'].includes(ev.key))
				) {
					return;
				}
				ev.preventDefault();
				ev.stopImmediatePropagation?.();
				syncDisabled();
			};
			host.addEventListener('click', block, true);
			host.addEventListener('keydown', block, true);
			syncDisabled();
		}
		const handle = () => {
			syncDisabled();
			onToggle();
		};
		fallbackDetails(host)?.addEventListener?.('toggle', handle);
		if (typeof window.MutationObserver === 'function') {
			new window.MutationObserver(handle).observe(host, {
				attributes: true,
				attributeFilter: ['open', 'aria-expanded'],
				childList: true,
				subtree: true,
			});
		}
	}

	function setSwitchLock(ctrl, open, reasonSel, reasonText) {
		if (!ctrl) {
			return;
		}
		if (!open) {
			const saved = lockedControls.get(ctrl);
			if (!saved) {
				return;
			}
			lockedControls.delete(ctrl);
			ctrl.removeAttribute?.('data-ran-booster-switch-locked');
			for (const [k, v] of [
				['aria-disabled', saved.ariaDis],
				['aria-describedby', saved.ariaDesc],
				['title', saved.title],
			]) {
				if (v === null || v === undefined) {
					ctrl.removeAttribute?.(k);
				} else {
					ctrl.setAttribute?.(k, v);
				}
			}
			if (saved.wrapper) {
				if (saved.hadTip) {
					saved.wrapper.setAttribute?.(
						'data-ran-booster-reason-tooltip',
						''
					);
				} else {
					saved.wrapper.removeAttribute?.(
						'data-ran-booster-reason-tooltip'
					);
				}
			}
			if (saved.reasonEl) {
				saved.reasonEl.textContent = saved.reasonText;
				saved.reasonEl.hidden = true;
			}
			return;
		}
		if (
			lockedControls.has(ctrl) ||
			ctrl.disabled ||
			attr(ctrl, 'aria-disabled') === 'true'
		) {
			return;
		}
		const wrapper = ctrl.closest?.('.ran-booster-reason-tooltip') || null;
		const reasonEl =
			(reasonSel && $(wrapper, reasonSel)) ||
			$(wrapper, '.ran-booster-reason-tooltip__bubble');
		lockedControls.set(ctrl, {
			ariaDis: ctrl.getAttribute?.('aria-disabled'),
			ariaDesc: ctrl.getAttribute?.('aria-describedby'),
			title: ctrl.getAttribute?.('title'),
			hadTip:
				wrapper?.hasAttribute?.('data-ran-booster-reason-tooltip') ||
				false,
			reasonText: reasonEl ? reasonEl.textContent : '',
			wrapper,
			reasonEl,
		});
		ctrl.setAttribute('aria-disabled', 'true');
		ctrl.setAttribute('data-ran-booster-switch-locked', '1');
		if (reasonEl) {
			reasonEl.textContent = reasonText;
			reasonEl.hidden = true;
			if (reasonEl.id) {
				ctrl.setAttribute('aria-describedby', reasonEl.id);
			}
		}
		wrapper?.setAttribute?.('data-ran-booster-reason-tooltip', '');
		if (reasonEl && window.ranBoosterReasonTooltipInitialized === true) {
			ctrl.removeAttribute?.('title');
		} else {
			ctrl.setAttribute?.('title', reasonText);
		}
	}

	function releaseAllSwitchLocks(scope = document) {
		$$(scope, '[data-ran-booster-switch-locked="1"]').forEach((ctrl) => {
			if (lockedControls.has(ctrl)) {
				setSwitchLock(ctrl, false);
				return;
			}
			ctrl.removeAttribute?.('data-ran-booster-switch-locked');
			if (
				ctrl.matches?.(
					'[data-ran-booster-managed-release-review], #ran-booster-release-readiness-check, [data-ran-booster-settings-reinstall], #ran-booster-branch-readiness-check'
				)
			) {
				ctrl.setAttribute('aria-disabled', 'false');
			} else {
				ctrl.removeAttribute?.('aria-disabled');
			}
			ctrl.removeAttribute?.('aria-describedby');
			ctrl.removeAttribute?.('title');
			const wrapper = ctrl.closest?.('.ran-booster-reason-tooltip');
			wrapper?.removeAttribute?.('data-ran-booster-reason-tooltip');
			const bubble = $(wrapper, '.ran-booster-reason-tooltip__bubble');
			if (bubble) {
				bubble.textContent = '';
				bubble.hidden = true;
			}
		});
	}

	function syncSwitchToBranchLocks(scope = document) {
		if (!scope) {
			return;
		}
		const open = isHostOpen(scope, 'package-switch-to-branch');
		const reason = __(
			'Close Switch to branch to use this action.',
			'ran-booster'
		);
		setSwitchLock(
			$(scope, '[data-ran-booster-managed-release-review]'),
			open,
			'[data-ran-booster-managed-release-review-reason]',
			reason
		);
		setSwitchLock(
			$(scope, '[data-ran-booster-managed-release-native-update]'),
			open,
			'[data-ran-booster-managed-release-native-update-reason]',
			reason
		);
		setSwitchLock(
			scope.getElementById?.('ran-booster-release-readiness-check') ||
				$(scope, '#ran-booster-release-readiness-check'),
			open,
			'[data-ran-booster-release-check-reason]',
			reason
		);
	}

	function syncSwitchToReleasesLocks(scope = document) {
		if (!scope) {
			return;
		}
		const open = isHostOpen(scope, 'package-switch-to-releases');
		const reason = __(
			'Close Switch to releases to use this action.',
			'ran-booster'
		);
		setSwitchLock(
			$(scope, '[data-ran-booster-settings-reinstall]'),
			open,
			'#ran-booster-reinstall-reason',
			reason
		);
		setSwitchLock(
			scope.getElementById?.('ran-booster-branch-readiness-check') ||
				$(scope, '#ran-booster-branch-readiness-check'),
			open,
			null,
			reason
		);
	}

	function readSessionFlag(key) {
		try {
			const val = key
				? window.sessionStorage?.getItem(`${READINESS_PREFIX}${key}`)
				: null;
			if (val === '1') {
				return true;
			}
			if (val === '0') {
				return false;
			}
			return undefined;
		} catch {
			return undefined;
		}
	}

	function writeSessionFlag(key, open) {
		if (!key) {
			return;
		}
		try {
			window.sessionStorage?.setItem(
				`${READINESS_PREFIX}${key}`,
				open ? '1' : '0'
			);
		} catch {
			// sessionStorage may be unavailable or restricted; fail safely.
		}
	}

	function recordMountedReadinessTrigger(trigger) {
		const key = attr(
			trigger?.closest?.('[data-ran-booster-readiness-session-key]'),
			'data-ran-booster-readiness-session-key'
		);
		if (!trigger || !key) {
			return;
		}
		const save = () => {
			const exp = attr(trigger, 'aria-expanded');
			if (exp === 'true' || exp === 'false') {
				writeSessionFlag(key, exp === 'true');
			}
		};
		if (typeof queueMicrotask === 'function') {
			queueMicrotask(save);
		} else {
			Promise.resolve().then(save);
		}
	}

	function cleanReleaseUrl(expectedResult, extraParam) {
		if (
			typeof window.history?.replaceState !== 'function' ||
			!window.location?.href
		) {
			return;
		}
		try {
			const url = new URL(window.location.href);
			if (
				url.searchParams.get('ran_booster_release_result') !==
					expectedResult &&
				url.searchParams.get(extraParam) !== '1'
			) {
				return;
			}
			[...RESULT_PARAMS, extraParam].forEach(
				(p) => p && url.searchParams.delete(p)
			);
			window.history.replaceState(window.history.state, '', url);
		} catch {
			// Ignore synthetic locations.
		}
	}

	function showManagedListError(browser, status) {
		const results = $(
			browser,
			'[data-ran-booster-managed-release-results]'
		);
		if (!browser || !results) {
			return;
		}
		browser.setAttribute('aria-busy', 'false');
		managedFocusHeld.delete(browser);
		const message = htmxFragmentError(
			status,
			__(
				'Booster did not receive a usable response from this site. Refresh the page and try again.',
				'ran-booster'
			)
		);
		$(
			results,
			'[data-ran-booster-managed-release-placeholder]'
		)?.setAttribute('hidden', '');
		$(results, '[data-ran-booster-managed-release-error]')?.remove();
		const notice = createInlineAlertNotice(
			message,
			'data-ran-booster-managed-release-error'
		);
		results.prepend(notice);
		const review = $(document, '[data-ran-booster-managed-release-review]');
		if (review && !review.disabled) {
			const reason = __(
				'Releases could not be loaded. Use Check now and try again.',
				'ran-booster'
			);
			review.type = 'button';
			review.removeAttribute('form');
			review.setAttribute('aria-disabled', 'true');
			review.classList?.remove?.('is-solid');
			review.classList?.add?.('is-outline');
			const wrapper = review.closest?.('.ran-booster-reason-tooltip');
			const reasonEl = $(
				wrapper,
				'[data-ran-booster-managed-release-review-reason]'
			);
			if (reasonEl) {
				reasonEl.textContent = reason;
				reasonEl.hidden = true;
				review.setAttribute('aria-describedby', reasonEl.id);
			}
			wrapper?.setAttribute?.('data-ran-booster-reason-tooltip', '');
			review.setAttribute('title', reason);
		}
		window.ranBoosterAnnounce?.(message, 'assertive', notice);
	}

	function syncUseReleasesState() {
		const btn = $(document, '[data-ran-booster-use-releases]');
		if (!btn) {
			return;
		}
		if (
			attr(btn, 'data-ran-booster-repository-changed') === '1' ||
			attr(btn, 'data-ran-booster-working-copy') === '1'
		) {
			btn.disabled = true;
			btn.setAttribute('aria-disabled', 'true');
			return;
		}
		const ready = btn.dataset?.ranBoosterUseReleasesReady === 'true';
		const wrapper = btn.closest?.('.ran-booster-reason-tooltip');
		const reason = $(wrapper, '[role="tooltip"]');
		if (ready) {
			wrapper?.removeAttribute?.('data-ran-booster-reason-tooltip');
			if (reason) {
				reason.hidden = true;
			}
			if (!btn.disabled) {
				btn.setAttribute('aria-disabled', 'false');
				if (reason && attr(btn, 'aria-describedby') === reason.id) {
					btn.removeAttribute('aria-describedby');
				}
			}
		} else {
			wrapper?.setAttribute?.('data-ran-booster-reason-tooltip', '');
			btn.setAttribute('aria-disabled', 'true');
			if (reason) {
				btn.setAttribute('aria-describedby', reason.id);
			}
		}
	}

	function restoreChannelFormState(
		form,
		{ failed = false, revertSwitch = false } = {}
	) {
		if (!form) {
			return;
		}
		delete form.dataset.ranBoosterChannelSubmitting;
		if (failed) {
			form.dataset.ranBoosterChannelFailed = '1';
			const save = $(form, '[data-ran-booster-toggle-save]');
			if (save) {
				save.hidden = false;
			}
		}
		const input = $(form, '[data-ran-booster-managed-release-channel]');
		if (input) {
			const preview =
				form.dataset?.ranBoosterReleaseChannelCurrent === 'prerelease';
			if (revertSwitch) {
				input.checked = preview;
				input.dispatchEvent?.(
					new CustomEvent('ran-booster:ui-switch-update', {
						bubbles: true,
					})
				);
			}
			syncPreviewToggleBadge(input, preview, false);
		}
	}

	const selectedChannel = (form) =>
		(
			$(form, 'input[name="release_channel"]:checked') ||
			(form?.id
				? $(
						document,
						`input[name="release_channel"][form="${form.id}"]:checked`
					)
				: null)
		)?.value || 'stable';

	function selectedSwitchRelease(panel) {
		const field = $(panel, '[data-ran-booster-switch-release-field]');
		const select = $(field, '[data-ran-booster-switch-release-select]');
		if (
			!field ||
			!select ||
			field.hidden ||
			select.disabled ||
			!select.value
		) {
			return null;
		}
		const opt =
			select.selectedOptions?.[0] ||
			Array.from(select.options || select.children || []).find(
				(item) => item.value === select.value
			) ||
			null;
		const tag = attr(opt, 'data-ran-booster-release-tag');
		return tag
			? {
					release_id: select.value,
					tag,
					latest_eligible:
						attr(opt, 'data-ran-booster-release-latest') === '1',
				}
			: null;
	}

	function syncSwitchCheckInputs(panel) {
		const switchForm = $(panel, '.ran-booster-release-switch-form');
		const checkForm = $(panel, '[data-ran-booster-switch-check-form]');
		if (!switchForm || !checkForm) {
			return;
		}
		const channel = selectedChannel(switchForm);
		const channelInput = $(
			checkForm,
			'[data-ran-booster-switch-check-channel]'
		);
		const checkedChannel =
			attr(panel, 'data-ran-booster-switch-checked-channel') ||
			channelInput?.value ||
			channel;
		if (channelInput) {
			channelInput.value = channel;
		}
		let nonces = {};
		try {
			nonces =
				JSON.parse(
					attr(panel, 'data-ran-booster-switch-check-nonces') || '{}'
				) || {};
		} catch {
			nonces = {};
		}
		const nonceInput = $(checkForm, 'input[name="_wpnonce"]');
		if (nonceInput && typeof nonces[channel] === 'string') {
			nonceInput.value = nonces[channel];
		}
		const selectedInput = $(checkForm, 'input[name="selected_release_id"]');
		if (selectedInput) {
			selectedInput.value =
				channel === checkedChannel
					? selectedSwitchRelease(panel)?.release_id || ''
					: '';
		}
	}

	function showSwitchCheckError(panel, message) {
		let notice = null;
		const step = $(
			panel,
			'[data-ran-booster-switch-releases-step="check"]'
		);
		if (step && typeof document.createElement === 'function') {
			$(panel, '[data-ran-booster-switch-check-error]')?.remove?.();
			notice = createInlineAlertNotice(
				message,
				'data-ran-booster-switch-check-error'
			);
			const row = $(step, '.ran-booster-switch-releases__check-row');
			if (row?.before) {
				row.before(notice);
			} else {
				step.prepend(notice);
			}
		}
		window.ranBoosterAnnounce?.(message, 'assertive', notice);
	}

	function markSwitchReadinessStale(panel) {
		if (!panel) {
			return;
		}
		$(panel, '[data-ran-booster-use-releases]')?.setAttribute?.(
			'data-ran-booster-use-releases-ready',
			'false'
		);
		panel.setAttribute?.('data-ran-booster-switch-releases-has-kept', '0');
		const summary = byId('ran-booster-switch-to-releases-status');
		if (summary) {
			summary.textContent = '';
			summary.hidden = true;
		}
		[
			'[data-ran-booster-switch-checked-release]',
			'[data-ran-booster-switch-checked-time]',
			'[data-ran-booster-switch-release-field]',
		].forEach((sel) => {
			const el = $(panel, sel);
			if (el) {
				el.hidden = true;
			}
		});
		const select = $(panel, '[data-ran-booster-switch-release-select]');
		if (select) {
			select.disabled = true;
			select.value = '';
		}
		syncUseReleasesState();
	}

	function setSwitchCheckBusy(panel, busy) {
		if (!panel) {
			return;
		}
		const btn = $(panel, '[data-ran-booster-switch-recheck]');
		if (busy) {
			panel.setAttribute?.('aria-busy', 'true');
			$(panel, '[data-ran-booster-use-releases]')?.setAttribute?.(
				'aria-disabled',
				'true'
			);
			if (btn) {
				btn.dataset.ranBoosterIdleLabel ||= btn.textContent || '';
				btn.textContent =
					attr(btn, 'data-ran-booster-busy-label') || btn.textContent;
				btn.setAttribute?.('aria-busy', 'true');
			}
			return;
		}
		panel.removeAttribute?.('aria-busy');
		if (btn) {
			if (btn.dataset?.ranBoosterIdleLabel) {
				btn.textContent = btn.dataset.ranBoosterIdleLabel;
				delete btn.dataset.ranBoosterIdleLabel;
			}
			btn.removeAttribute?.('aria-busy');
		}
		syncUseReleasesState();
	}

	function triggerSwitchCheck(panel, focusTarget = null) {
		const checkForm = $(panel, '[data-ran-booster-switch-check-form]');
		if (!attr(checkForm, 'hx-post')) {
			return;
		}
		syncSwitchCheckInputs(panel);
		pendingCheckFocus = focusTarget;
		if (typeof window.htmx?.trigger === 'function') {
			window.htmx.trigger(checkForm, 'submit');
		} else {
			checkForm.requestSubmit?.();
		}
	}

	function resetSwitchReleasesStep(panel) {
		if (!panel) {
			return;
		}
		switchPreflightToken += 1;
		activeSwitchPreflightToken = 0;
		const useReleasesBtn = $(panel, '[data-ran-booster-use-releases]');
		if (useReleasesBtn) {
			window.htmx?.trigger?.(useReleasesBtn, 'htmx:abort');
			setTriggerBusy(useReleasesBtn, false);
		}
		const confirm = $(
			panel,
			'[data-ran-booster-switch-releases-step="confirm"]'
		);
		const check = $(
			panel,
			'[data-ran-booster-switch-releases-step="check"]'
		);
		if (confirm) {
			confirm.replaceChildren();
			confirm.hidden = true;
		}
		if (check) {
			check.hidden = false;
		}
		cleanReleaseUrl('switch_choose', 'ran_booster_switch_releases_open');
	}

	function closeSwitchDisclosure(
		panel,
		name,
		resetStep,
		syncLocks,
		focusTrigger = false
	) {
		resetStep(panel);
		const host =
			panel?.closest?.(`[data-ran-booster-ui-disclosure="${name}"]`) ||
			$(document, `[data-ran-booster-ui-disclosure="${name}"]`);
		if (host) {
			const details = fallbackDetails(host);
			const trig = details
				? $(details, 'summary')
				: disclosureTrigger(host);
			setDisclosureOpen?.(host, false);
			details?.removeAttribute?.('open');
			syncLocks(document);
			if (focusTrigger) {
				trig?.focus?.({ preventScroll: true });
			}
			return;
		}
		syncLocks(document);
	}

	function syncSwitchChoiceHidden(hiddenHost, fieldsJson) {
		if (!hiddenHost) {
			return;
		}
		try {
			const fields = JSON.parse(fieldsJson || '{}');
			if (!fields || typeof fields !== 'object') {
				return;
			}
			const keys = Object.keys(fields);
			$$(hiddenHost, 'input[type="hidden"]').forEach(
				(input) => !keys.includes(input.name) && input.remove?.()
			);
			for (const [name, value] of Object.entries(fields)) {
				let input = $(hiddenHost, `input[name="${name}"]`);
				if (!input) {
					input = document.createElement('input');
					input.type = 'hidden';
					input.name = name;
					hiddenHost.appendChild(input);
				}
				input.value = String(value);
			}
		} catch {
			// Keep existing server-rendered inputs if metadata is malformed.
		}
	}

	function applySwitchDialogChoice(radio) {
		const container = radio.closest?.(
			'[data-ran-booster-switch-confirmation]'
		);
		const form = $(container, 'form.ran-booster-switch-confirmation__form');
		if (!container || !form) {
			return;
		}
		const index =
			attr(radio, 'data-ran-booster-switch-target-radio') ||
			radio.value ||
			'0';
		const label = attr(radio, 'data-choice-label');
		const tone = attr(radio, 'data-choice-tone') || 'amber';
		const olderField = attr(radio, 'data-choice-older-field');
		const consentText = attr(radio, 'data-choice-consent-label');
		syncSwitchChoiceHidden(
			$(form, '[data-ran-booster-switch-choice-hidden]'),
			attr(radio, 'data-choice-fields')
		);
		const noticeSlot = $(
			container,
			'[data-ran-booster-switch-notice-slot]'
		);
		const shelf = $(container, '[data-ran-booster-switch-choice-notices]');
		if (noticeSlot && shelf) {
			const prev = noticeSlot.dataset?.ranBoosterActiveChoice || '0';
			const prevBucket = $(
				shelf,
				`[data-ran-booster-switch-choice-notice="${prev}"]`
			);
			if (prevBucket && noticeSlot.children?.length) {
				prevBucket.replaceChildren(...Array.from(noticeSlot.children));
			}
			const nextBucket = $(
				shelf,
				`[data-ran-booster-switch-choice-notice="${index}"]`
			);
			noticeSlot.replaceChildren(
				...(nextBucket ? Array.from(nextBucket.children) : [])
			);
			if (noticeSlot.dataset) {
				noticeSlot.dataset.ranBoosterActiveChoice = index;
			}
		}
		const consent = $(form, '[data-ran-booster-switch-consent]');
		if (consent) {
			consent.checked = false;
			if (olderField) {
				consent.setAttribute('name', olderField);
				consent.setAttribute('value', '1');
			} else {
				consent.removeAttribute('name');
				consent.removeAttribute('value');
			}
		}
		const consentLabel = $(form, '[data-ran-booster-switch-consent-label]');
		if (consentLabel && consentText) {
			consentLabel.textContent = consentText;
		}
		const submitBtn = form.id
			? $(document, `button[type="submit"][form="${form.id}"]`)
			: null;
		if (submitBtn) {
			if (label) {
				submitBtn.textContent = label;
			}
			submitBtn.classList?.toggle(
				'ran-booster-button--caution',
				tone === 'amber'
			);
			submitBtn.classList?.toggle(
				'ran-booster-button--danger',
				tone === 'danger'
			);
			submitBtn.disabled = true;
			submitBtn.removeAttribute?.('aria-disabled');
		}
		const card = $(container, '[data-ran-booster-transition-card]');
		if (card) {
			card.classList?.remove(
				'is-tone-mist',
				'is-tone-sage',
				'is-tone-amber',
				'is-tone-danger'
			);
			card.classList?.add(`is-tone-${tone}`);
			card.setAttribute('data-ran-booster-transition-tone', tone);
		}
		const popup = $(
			document,
			'.ran-booster-ui-dialog-portal .ran-booster-transition-dialog[role="dialog"]'
		);
		if (popup) {
			popup.classList?.remove('is-tone-amber', 'is-tone-danger');
			popup.classList?.add(`is-tone-${tone}`);
			popup.setAttribute('data-ran-booster-dialog-tone', tone);
			const hdr = $(popup, '.ran-booster-transition-dialog__header');
			hdr?.classList?.remove('is-tone-amber', 'is-tone-danger');
			hdr?.classList?.add(`is-tone-${tone}`);
		}
	}

	const returnBranchInput = (panel) =>
		$(panel, '#ran-booster-return-target-branch') ||
		$(panel, 'input[name="target_branch"]');

	function clearReturnBranchError(panel) {
		const ind = $(panel, '[data-ran-booster-return-branch-error]');
		const input = returnBranchInput(panel);
		if (ind) {
			const txt =
				$(ind, '[data-ran-booster-return-branch-error-text]') ||
				$(ind, 'span');
			if (txt) {
				txt.textContent = '';
			}
			ind.hidden = true;
		}
		if (input) {
			input.removeAttribute?.('aria-invalid');
			updateDescribedBy?.(input, ind?.id, false);
		}
	}

	function setReturnLookupStatus(panel, state, content, fallback) {
		if (state === 'clear' || state === 'ok') {
			clearReturnBranchError(panel);
		}
		const statusEl = $(panel, '[data-ran-booster-return-lookup-status]');
		if (!statusEl) {
			return;
		}
		statusEl.replaceChildren();
		statusEl.classList?.toggle?.('is-ok', state === 'ok');
		statusEl.classList?.toggle?.('is-error', state === 'error');
		statusEl.hidden = true;
		if (state === 'clear') {
			return;
		}
		replaceWithFragmentChildren(
			statusEl,
			content,
			state === 'ok' ? '' : fallback
		);
		const text = (statusEl.textContent || fallback || '').trim();
		statusEl.hidden = !text;
		if (text) {
			window.ranBoosterAnnounce?.(
				text,
				state === 'ok' ? 'polite' : 'assertive',
				statusEl
			);
		}
	}

	function applyReturnLookupFragment(panel, fragment, fallback) {
		const input = returnBranchInput(panel);
		const state =
			attr(fragment, 'data-ran-booster-return-lookup-state') || 'error';
		if (state === 'ok') {
			const resolved = attr(
				fragment,
				'data-ran-booster-return-resolved-branch'
			);
			if (input && !input.value.trim() && resolved) {
				input.value = resolved;
			}
			setReturnLookupStatus(panel, 'ok', fragment, '');
			return;
		}
		if (state === 'field_error') {
			const ind = $(panel, '[data-ran-booster-return-branch-error]');
			if (!ind) {
				setReturnLookupStatus(panel, 'error', fragment, fallback);
				return;
			}
			setReturnLookupStatus(panel, 'clear', null, '');
			replaceWithFragmentChildren(
				$(ind, '[data-ran-booster-return-branch-error-text]') ||
					$(ind, 'span') ||
					ind,
				fragment,
				fallback
			);
			ind.hidden = false;
			if (input) {
				input.setAttribute?.('aria-invalid', 'true');
				updateDescribedBy?.(input, ind.id, true, true);
				input.focus?.({ preventScroll: true });
			}
			return;
		}
		clearReturnBranchError(panel);
		setReturnLookupStatus(panel, 'error', fragment, fallback);
	}

	function resetReturnStep(panel, focusBranch = false) {
		if (!panel) {
			return;
		}
		returnPreflightToken += 1;
		activeReturnPreflightToken = 0;
		[
			$(panel, '.ran-booster-release-return-form'),
			$(panel, '[data-ran-booster-return-lookup]'),
			$(panel, '[data-ran-booster-return-branch-list]'),
		].forEach((requestElt) => {
			if (requestElt) {
				window.htmx?.trigger?.(requestElt, 'htmx:abort');
				restoreReadOnlyBusy(requestElt);
			}
		});
		const choose = $(panel, '[data-ran-booster-return-step="choose"]');
		const confirm = $(panel, '[data-ran-booster-return-step="confirm"]');
		if (confirm) {
			confirm.replaceChildren();
			confirm.hidden = true;
		}
		if (choose) {
			choose.hidden = false;
		}
		cleanReleaseUrl('return_choose', 'ran_booster_return_branch');
		if (focusBranch) {
			returnBranchInput(panel)?.focus?.({ preventScroll: true });
		}
	}

	function filterReturnBranchRows(pickerPanel, query = '') {
		const listEl = $(pickerPanel, '[data-ran-booster-branch-picker-list]');
		if (!listEl) {
			return;
		}
		const statusEl = $(
			pickerPanel,
			'[data-ran-booster-branch-picker-status]'
		);
		const needle = String(query || '')
			.trim()
			.toLowerCase();
		const rows = Array.from(listEl.children || []);
		let visible = 0;
		rows.forEach((row) => {
			const name = (
				attr(row, 'data-ran-booster-branch-row') ||
				attr(
					$(row, '[data-ran-booster-branch-option]'),
					'data-ran-booster-branch-option'
				)
			).toLowerCase();
			const match = !needle || name.includes(needle);
			row.hidden = !match;
			if (match) {
				visible += 1;
			}
		});
		listEl.hidden = visible === 0;
		if (!statusEl) {
			return;
		}
		const base = attr(
			pickerPanel,
			'data-ran-booster-branch-picker-base-status'
		);
		statusEl.classList?.remove?.('is-error');
		if (rows.length > 0 && visible === 0 && needle) {
			const msg = __(
				'No listed branches match your filter. Type a branch name directly if needed.',
				'ran-booster'
			);
			statusEl.textContent = msg;
			statusEl.hidden = false;
			window.ranBoosterAnnounce?.(msg, 'polite', statusEl);
		} else {
			statusEl.textContent = base;
			statusEl.hidden = !base;
		}
	}

	function selectReturnBranchOption(form, optionBtn) {
		const branchName = attr(optionBtn, 'data-ran-booster-branch-option');
		if (!branchName || !form) {
			return;
		}
		const input = $(form, 'input[name="target_branch"]');
		const picker = $(form, '[data-ran-booster-return-branch-picker-panel]');
		if (input) {
			input.value = branchName;
			input.dispatchEvent?.(new Event('input', { bubbles: true }));
			input.dispatchEvent?.(new Event('change', { bubbles: true }));
			input.focus?.({ preventScroll: true });
		}
		if (picker) {
			picker.hidden = true;
		}
	}

	function openReturnConfirmDialog(reviewBtn) {
		const source = $(
			reviewBtn.closest?.('[data-ran-booster-return-step="confirm"]'),
			'[data-ran-booster-return-dialog-source]'
		);
		const body = $(source, '[data-ran-booster-dialog-body]');
		const fallbackSubmit = () =>
			$(
				reviewBtn.closest?.(
					'[data-ran-booster-switch-to-branch-panel]'
				),
				'.ran-booster-release-return-form'
			)?.submit?.();
		if (
			!source ||
			!body ||
			typeof window.ranBoosterOpenDialog !== 'function'
		) {
			fallbackSubmit();
			return;
		}
		const footer = $(source, '[data-ran-booster-dialog-footer]');
		const consent = $(body, '[data-ran-booster-switch-consent]');
		const confirmBtn = $(footer, 'button[type="submit"]');
		if (consent) {
			consent.checked = false;
		}
		if (confirmBtn) {
			confirmBtn.disabled = Boolean(consent);
		}
		const dialogErr = $(body, '#ran-booster-return-dialog-error');
		if (dialogErr) {
			dialogErr.hidden = true;
		}
		const handle = window.ranBoosterOpenDialog(reviewBtn, body, {
			title: attr(source, 'data-ran-booster-dialog-title'),
			headerTone: attr(source, 'data-ran-booster-dialog-tone'),
			footer: footer || undefined,
			size: 'medium',
			className:
				attr(source, 'data-ran-booster-dialog-class') ||
				'ran-booster-switch-dialog',
			closeLabel: __('Close', 'ran-booster'),
			disablePointerDismissal: true,
			canClose: () => !$(body, '[aria-busy="true"]'),
			onClose() {
				if (activeReturnHandle === handle) {
					activeReturnHandle = null;
				}
				cleanReleaseUrl('return_choose', 'ran_booster_return_branch');
			},
		});
		if (!handle) {
			fallbackSubmit();
			return;
		}
		activeReturnHandle = handle;
		window.htmx?.process?.(body);
		if (footer) {
			window.htmx?.process?.(footer);
		}
		const cancelBtn = $(footer, '[data-ran-booster-switch-dialog-cancel]');
		if (cancelBtn && !boundReturnCancels.has(cancelBtn)) {
			boundReturnCancels.add(cancelBtn);
			cancelBtn.addEventListener(
				'click',
				() =>
					!cancelBtn.disabled &&
					!$(body, '[aria-busy="true"]') &&
					activeReturnHandle?.close?.()
			);
		}
	}

	// Direct Branch Switcher (Branch deployment settings — server fragment owned by PackageAdminController).
	function setDirectBranchError(container, content) {
		const notice = $(container, '[data-ran-booster-branch-switch-error]');
		const text = $(
			container,
			'[data-ran-booster-branch-switch-error-message]'
		);
		if (!notice || !text) {
			return;
		}
		if (!content) {
			text.replaceChildren();
			notice.hidden = true;
			return;
		}
		replaceWithFragmentChildren(text, content);
		notice.hidden = false;
		const msg = (text.textContent || '').trim();
		if (msg) {
			window.ranBoosterAnnounce?.(msg, 'assertive', notice);
		}
	}

	const readDirectField = (form, sel) =>
		$(form, sel) ||
		(form?.id
			? $(
					document,
					sel
						.split(',')
						.map((p) => `${p.trim()}[form="${form.id}"]`)
						.join(', ')
				)
			: null);

	function directBranchBlocked(preview, form) {
		if (
			!preview ||
			attr(preview, 'data-ran-booster-branch-paused') === '1' ||
			attr(preview, 'data-ran-booster-branch-working-copy') === '1'
		) {
			return true;
		}
		const policy = readDirectField(
			form,
			'.ran-booster-deployment-policy-input, select[name="ran_booster[deployment_policy]"]'
		);
		return policy
			? String(policy.value || '')
					.trim()
					.toLowerCase() === 'disabled'
			: attr(preview, 'data-ran-booster-branch-policy-disabled') === '1';
	}

	const directBranchSnapshot = (form, branchInput, preview) =>
		JSON.stringify([
			String(branchInput?.value || '').trim(),
			attr(preview, 'data-ran-booster-saved-branch').trim(),
			...[
				'.ran-booster-provider-input, [name="ran_booster[provider]"]',
				'.ran-booster-repository-input, [name="ran_booster[repository]"]',
				'.ran-booster-credential-input, [name="ran_booster[credential_id]"]',
				'.ran-booster-subdirectory-input, input[name="ran_booster[subdirectory]"]',
				'.ran-booster-deployment-policy-input, select[name="ran_booster[deployment_policy]"]',
			].map((sel) =>
				String(readDirectField(form, sel)?.value || '').trim()
			),
		]);

	const directBranchInputs = (form, name) => [
		...new Set([
			...$$(form, `input[name="${name}"]`),
			...(form?.id
				? $$(document, `input[name="${name}"][form="${form.id}"]`)
				: []),
		]),
	];

	function clearDirectBranchFields(form) {
		if (!form) {
			return;
		}
		delete form.dataset?.ranBoosterBranchSwitchConfirmed;
		DIRECT_FIELDS.forEach((name) =>
			directBranchInputs(form, name).forEach((input) => {
				input.value = '';
				input.checked = false;
				input.required = false;
				input.removeAttribute?.('required');
			})
		);
	}

	function setDirectBranchHidden(form, name, value) {
		let canonical = null;
		directBranchInputs(form, name).forEach((node) => {
			if (node.type === 'hidden' && form.contains?.(node) && !canonical) {
				canonical = node;
				return;
			}
			node.disabled = true;
			node.remove?.();
		});
		if (!canonical) {
			canonical = document.createElement('input');
			canonical.type = 'hidden';
			canonical.name = name;
			form.appendChild(canonical);
		}
		canonical.disabled = false;
		canonical.value = value;
	}

	function shouldInterceptDirectSave(form) {
		if (
			!form ||
			form.id !== 'ran-booster-package-edit-form' ||
			form.dataset?.ranBoosterBranchSwitchConfirmed === '1'
		) {
			return false;
		}
		const branchInput = readDirectField(form, '.ran-booster-branch-input');
		const preview = $(
			branchInput?.closest?.('[data-ran-booster-branch-field]') ||
				document,
			'[data-ran-booster-branch-change-preview]'
		);
		const saved = attr(preview, 'data-ran-booster-saved-branch').trim();
		return (
			Boolean(saved) &&
			String(branchInput?.value || '').trim() !== saved &&
			!directBranchBlocked(preview, form)
		);
	}

	async function runDirectBranchPreflight(form, trigger) {
		const branchInput = readDirectField(form, '.ran-booster-branch-input');
		const field =
			branchInput?.closest?.('[data-ran-booster-branch-field]') ||
			$(document, '[data-ran-booster-branch-field]');
		const preview = $(field, '[data-ran-booster-branch-change-preview]');
		if (!branchInput || !field || !preview) {
			return;
		}
		const cfg = window.ranBoosterRepoPicker;
		const host = $(
			document,
			'[data-ran-booster-branch-switch-dialog-host]'
		);
		if (
			!host ||
			host.isConnected === false ||
			typeof window.ranBoosterOpenDialog !== 'function' ||
			!cfg?.ajaxUrl ||
			!cfg?.branchSwitchPreflightAction ||
			!cfg?.branchNonce ||
			typeof window.htmx?.ajax !== 'function'
		) {
			setDirectBranchError(
				field,
				__(
					'The branch switch confirmation dialog is unavailable. Refresh the page and try again.',
					'ran-booster'
				)
			);
			return;
		}
		if (
			!$(field, '[data-ran-booster-branch-switch-confirm]') &&
			typeof form.checkValidity === 'function' &&
			!form.checkValidity()
		) {
			form.reportValidity?.();
			return;
		}
		if (
			form.dataset?.ranBoosterBranchSwitchChecking === '1' ||
			attr(trigger, 'aria-disabled') === 'true'
		) {
			return;
		}
		const seq = (directPreflightSeq.get(form) || 0) + 1;
		directPreflightSeq.set(form, seq);
		const snap = directBranchSnapshot(form, branchInput, preview);
		form.dataset.ranBoosterBranchSwitchChecking = '1';
		setDirectBranchError(field, '');
		setTriggerBusy(trigger, true);

		const params = {
			action: cfg.branchSwitchPreflightAction,
			nonce: cfg.branchNonce,
			context: 'edit',
			package_type:
				attr(field, 'data-ran-booster-branch-package-type') || 'plugin',
			branch: String(branchInput.value || '').trim(),
		};
		for (const [name, sel] of [
			[
				'provider',
				'.ran-booster-provider-input, [name="ran_booster[provider]"]',
			],
			[
				'repository',
				'.ran-booster-repository-input, [name="ran_booster[repository]"]',
			],
			[
				'credential_id',
				'.ran-booster-credential-input, [name="ran_booster[credential_id]"]',
			],
			[
				'expected_credential_id',
				'input[name="ran_booster[expected_credential_id]"]',
			],
			[
				'provider_repository_id',
				'.ran-booster-provider-repository-id-input, input[name="ran_booster[provider_repository_id]"]',
			],
			[
				'expected_source_revision',
				'input[name="ran_booster[expected_source_revision]"]',
			],
			['file', 'input[name="ran_booster[file]"]'],
			['stylesheet', 'input[name="ran_booster[stylesheet]"]'],
			[
				'subdirectory',
				'.ran-booster-subdirectory-input, input[name="ran_booster[subdirectory]"]',
			],
			[
				'deployment_policy',
				'.ran-booster-deployment-policy-input, select[name="ran_booster[deployment_policy]"]',
			],
		]) {
			const el = readDirectField(form, sel);
			if (el && typeof el.value === 'string') {
				params[name] = el.value;
			}
		}

		let result;
		try {
			result = await postHtmxFragment(
				cfg.ajaxUrl,
				params,
				'[data-ran-booster-branch-switch-dialog-fragment], [data-ran-booster-branch-switch-error-fragment]'
			);
		} finally {
			if (directPreflightSeq.get(form) === seq) {
				delete form.dataset.ranBoosterBranchSwitchChecking;
				setTriggerBusy(trigger, false);
			}
		}
		if (
			directPreflightSeq.get(form) !== seq ||
			form.isConnected === false ||
			branchInput.isConnected === false ||
			directBranchBlocked(preview, form) ||
			snap !== directBranchSnapshot(form, branchInput, preview)
		) {
			return;
		}
		if (
			!result.ok ||
			!result.fragment ||
			result.fragment.matches?.(
				'[data-ran-booster-branch-switch-error-fragment]'
			)
		) {
			setDirectBranchError(
				field,
				result.fragment ||
					htmxFragmentError(
						result.status,
						__(
							'The target branch could not be checked. No package was installed and no package settings were changed.',
							'ran-booster'
						),
						{ branch: true }
					)
			);
			return;
		}
		const frag = result.fragment;
		const [targetBranch, targetCommit, targetSubdir, confirmNonce] = [
			attr(frag, 'data-target-branch'),
			attr(frag, 'data-target-commit'),
			attr(frag, 'data-target-subdirectory'),
			attr(frag, 'data-confirm-nonce'),
		];
		if (!targetBranch || !targetCommit || !confirmNonce) {
			setDirectBranchError(
				field,
				__(
					'The target branch could not be verified. Refresh the page and try again.',
					'ran-booster'
				)
			);
			return;
		}
		let submitting = false;
		const dialog = openFragmentDialog(trigger || branchInput, host, frag, {
			canClose: () => !submitting,
			onClose: () => !submitting && clearDirectBranchFields(form),
		});
		if (!dialog) {
			setDirectBranchError(
				field,
				__(
					'The branch switch confirmation dialog is unavailable. Refresh the page and try again.',
					'ran-booster'
				)
			);
			return;
		}
		const consent = $(dialog.body, '[data-ran-booster-switch-consent]');
		const cancelBtn = $(
			dialog.footer,
			'[data-ran-booster-branch-switch-dialog-cancel]'
		);
		const confirmBtn = $(
			dialog.footer,
			'[data-ran-booster-branch-switch-dialog-confirm]'
		);
		if (consent && confirmBtn) {
			confirmBtn.disabled = !consent.checked;
			consent.addEventListener(
				'change',
				() => (confirmBtn.disabled = !consent.checked)
			);
		}
		confirmBtn?.addEventListener('click', () => {
			if (confirmBtn.disabled || submitting) {
				return;
			}
			if (
				form.isConnected === false ||
				branchInput.isConnected === false ||
				directBranchBlocked(preview, form) ||
				snap !== directBranchSnapshot(form, branchInput, preview)
			) {
				dialog.handle.close();
				setDirectBranchError(
					field,
					__(
						'Branch settings changed before confirmation. Try again.',
						'ran-booster'
					)
				);
				return;
			}
			const inline = $(field, '[data-ran-booster-branch-switch-confirm]');
			if (inline) {
				inline.replaceChildren?.();
				inline.hidden = true;
			}
			branchInput.value = targetBranch;
			setDirectBranchHidden(
				form,
				'ran_booster[confirm_branch_switch]',
				'1'
			);
			setDirectBranchHidden(
				form,
				'ran_booster[confirmed_branch]',
				targetBranch
			);
			setDirectBranchHidden(
				form,
				'ran_booster[confirmed_commit]',
				targetCommit
			);
			setDirectBranchHidden(
				form,
				'ran_booster[confirmed_subdirectory]',
				targetSubdir
			);
			setDirectBranchHidden(
				form,
				'ran_booster[confirmed_branch_switch_nonce]',
				confirmNonce
			);
			if (
				typeof form.checkValidity === 'function' &&
				!form.checkValidity()
			) {
				clearDirectBranchFields(form);
				dialog.handle.close();
				form.reportValidity?.();
				return;
			}
			submitting = true;
			confirmBtn.setAttribute(
				'data-ran-booster-busy-label',
				__('Switching…', 'ran-booster')
			);
			setTriggerBusy(
				confirmBtn,
				true,
				$(form, '[data-ran-booster-submit-busy-status]'),
				[cancelBtn, consent]
			);
			const isOwn = (ev) =>
				(ev.detail?.elt || ev.target) === form ||
				ev.detail?.requestConfig?.elt === form;
			const stop = () =>
				listeners.forEach(([type, fn]) =>
					document.removeEventListener(type, fn)
				);
			const end = (ok) => {
				if (!submitting) {
					return;
				}
				submitting = false;
				stop();
				setTriggerBusy(confirmBtn, false);
				if (ok) {
					dialog.handle.close();
				} else {
					clearDirectBranchFields(form);
					dialog.handle.teardown();
				}
			};
			const listeners = [
				[
					'htmx:beforeOnLoad',
					(ev) =>
						isOwn(ev) &&
						(Number(ev.detail?.xhr?.status || 0) < 200 ||
							Number(ev.detail?.xhr?.status || 0) >= 300) &&
						end(false),
				],
				[
					'htmx:afterRequest',
					(ev) => {
						if (!isOwn(ev)) {
							return;
						}
						const xhr = ev.detail?.xhr;
						const ok = Boolean(
							xhr &&
							xhr.status >= 200 &&
							xhr.status < 300 &&
							ev.detail?.successful !== false
						);
						if (
							!ok ||
							!xhr.getResponseHeader?.('HX-Location')?.trim()
						) {
							end(ok);
						}
					},
				],
				['htmx:responseError', (ev) => isOwn(ev) && end(false)],
				['htmx:sendError', (ev) => isOwn(ev) && end(false)],
				['htmx:timeout', (ev) => isOwn(ev) && end(false)],
				['htmx:onLoadError', (ev) => isOwn(ev) && end(false)],
				[
					'htmx:sendAbort',
					(ev) => {
						if (isOwn(ev)) {
							submitting = false;
							stop();
							setTriggerBusy(confirmBtn, false);
						}
					},
				],
			];
			listeners.forEach(([type, fn]) => listen(type, fn));
			form.dataset.ranBoosterBranchSwitchConfirmed = '1';
			if (typeof form.requestSubmit === 'function') {
				form.requestSubmit();
			} else {
				form.submit();
			}
		});
	}

	function initAll() {
		syncUseReleasesState();
		$$(document, '[data-ran-booster-readiness-session-key]').forEach(
			(host) => {
				if (readinessHosts.has(host)) {
					return;
				}
				readinessHosts.add(host);
				const key = attr(
					host,
					'data-ran-booster-readiness-session-key'
				);
				if (!key) {
					return;
				}
				const saved = readSessionFlag(key);
				const details = $(
					host,
					':scope > details[data-ran-booster-ui-disclosure-fallback]'
				);
				if (details) {
					if (typeof saved === 'boolean' && details.open !== saved) {
						details.open = saved;
					}
					let known = Boolean(details.open);
					details.addEventListener?.('toggle', () => {
						const next = Boolean(details.open);
						if (next !== known) {
							known = next;
							writeSessionFlag(key, next);
						}
					});
					return;
				}
				const trig = $(host, '[role="button"][aria-expanded]');
				if (
					trig &&
					typeof saved === 'boolean' &&
					(attr(trig, 'aria-expanded') === 'true') !== saved
				) {
					trig.click?.();
				}
			}
		);
		$$(document, 'form.ran-booster-release-channel-form').forEach(
			(form) => {
				if (channelForms.has(form)) {
					return;
				}
				channelForms.add(form);
				const save = $(form, '[data-ran-booster-toggle-save]');
				if (save && form.dataset?.ranBoosterChannelFailed !== '1') {
					save.hidden = true;
				}
			}
		);
		$$(document, '[data-ran-booster-switch-to-branch-panel]').forEach(
			(panel) => {
				if (returnPanels.has(panel)) {
					return;
				}
				returnPanels.add(panel);
				const form = $(panel, '.ran-booster-release-return-form');
				const input = returnBranchInput(panel);
				if (input && form) {
					const clearErr = () => clearReturnBranchError(panel);
					input.addEventListener('input', clearErr);
					input.addEventListener('change', clearErr);
					const doc = input.ownerDocument || document;
					if (
						attr(input, 'aria-invalid') === 'true' &&
						!input.disabled &&
						(!doc.activeElement || doc.activeElement === doc.body)
					) {
						input.focus?.({ preventScroll: true });
					}
					input.addEventListener('keydown', (ev) => {
						if (ev.key !== 'Enter') {
							return;
						}
						ev.preventDefault();
						const btn = $(panel, '[data-ran-booster-use-branch]');
						if (
							!btn ||
							btn.disabled ||
							attr(btn, 'aria-disabled') === 'true'
						) {
							return;
						}
						if (typeof form.requestSubmit === 'function') {
							form.requestSubmit(btn);
						} else {
							form.dispatchEvent?.(
								new Event('submit', {
									bubbles: true,
									cancelable: true,
								})
							);
						}
					});
				}
				const host = panel.closest?.(
					'[data-ran-booster-ui-disclosure="package-switch-to-branch"]'
				);
				if (host) {
					let wasOpen = isHostOpen(
						document,
						'package-switch-to-branch'
					);
					watchSwitchDisclosure(host, () => {
						const nowOpen = isHostOpen(
							document,
							'package-switch-to-branch'
						);
						if (wasOpen && !nowOpen) {
							resetReturnStep(panel);
						}
						wasOpen = nowOpen;
						syncSwitchToBranchLocks(document);
					});
				}
			}
		);
		syncSwitchToBranchLocks(document);
		$$(document, '[data-ran-booster-switch-to-releases-panel]').forEach(
			(panel) => {
				const input = $(panel, '[data-ran-booster-release-channel]');
				if (input) {
					syncPreviewToggleBadge(
						input,
						input.type === 'checkbox'
							? Boolean(input.checked)
							: input.value === 'prerelease'
					);
				}
				syncSwitchCheckInputs(panel);
				const host = panel.closest?.(
					'[data-ran-booster-ui-disclosure="package-switch-to-releases"]'
				);
				if (!host || releasePanels.has(host)) {
					return;
				}
				releasePanels.add(host);
				const maybeCheck = () => {
					if (
						attr(host, 'data-ran-booster-disclosure-disabled') ===
						'true'
					) {
						return;
					}
					const cur = $(
						host,
						'[data-ran-booster-switch-to-releases-panel]'
					);
					if (!cur) {
						return;
					}
					if (cur.dataset.ranBoosterSwitchReleasesHasKept === '1') {
						const slot = $(
							cur,
							'[data-ran-booster-switch-release-picker-slot]'
						);
						if (
							attr(slot, 'hx-post') &&
							host.dataset.ranBoosterSwitchPickerLoaded !== '1' &&
							typeof window.htmx?.trigger === 'function'
						) {
							host.dataset.ranBoosterSwitchPickerLoaded = '1';
							syncSwitchCheckInputs(cur);
							window.htmx.trigger(
								slot,
								'ran-booster:load-picker'
							);
						}
						return;
					}
					if (host.dataset.ranBoosterSwitchAutoChecked !== '1') {
						host.dataset.ranBoosterSwitchAutoChecked = '1';
						triggerSwitchCheck(cur, 'auto');
					}
				};
				let wasOpen = isHostOpen(
					document,
					'package-switch-to-releases'
				);
				if (wasOpen) {
					maybeCheck();
				}
				watchSwitchDisclosure(host, () => {
					const nowOpen = isHostOpen(
						document,
						'package-switch-to-releases'
					);
					if (!wasOpen && nowOpen) {
						maybeCheck();
					} else if (wasOpen && !nowOpen) {
						resetSwitchReleasesStep(
							$(
								host,
								'[data-ran-booster-switch-to-releases-panel]'
							)
						);
					}
					wasOpen = nowOpen;
					syncSwitchToReleasesLocks(document);
				});
			}
		);
		syncSwitchToReleasesLocks(document);
		const browser = $(
			document,
			'[data-ran-booster-managed-release-browser]'
		);
		if (
			browser &&
			browser.dataset?.ranBoosterManagedReleaseBrowserDisabled !==
				'true' &&
			!managedBrowsers.has(browser)
		) {
			const listForm = $(
				browser,
				'[data-ran-booster-managed-release-list-form]'
			);
			if (listForm) {
				managedBrowsers.add(browser);
				if (!attr(listForm, 'hx-trigger').includes('load ')) {
					const host = browser.closest?.(
						'[data-ran-booster-ui-disclosure]'
					);
					if (host && window.MutationObserver) {
						const load = () => {
							if (isDisclosureOpen?.(host)) {
								obs.disconnect();
								if (
									listForm.isConnected &&
									typeof window.htmx?.trigger === 'function'
								) {
									window.htmx.process?.(listForm);
									window.htmx.trigger(
										listForm,
										'ran-booster:load-managed-releases'
									);
								}
							}
						};
						const obs = new window.MutationObserver(load);
						obs.observe(host, {
							attributes: true,
							attributeFilter: ['open', 'aria-expanded'],
							childList: true,
							subtree: true,
						});
						load();
					}
				}
			}
		}
	}

	function onCaptureClick(ev) {
		if (ev.target?.closest?.('[data-ran-booster-switch-locked="1"]')) {
			ev.preventDefault();
			ev.stopPropagation();
			return;
		}
		const saveBtn = ev.target?.closest?.(SAVE_SEL);
		if (saveBtn && !saveBtn.disabled) {
			const form =
				saveBtn.form ||
				byId(attr(saveBtn, 'form') || 'ran-booster-package-edit-form');
			const busy =
				attr(saveBtn, 'aria-disabled') === 'true' ||
				form?.dataset?.ranBoosterBranchSwitchChecking === '1';
			if (busy || shouldInterceptDirectSave(form)) {
				ev.preventDefault();
				ev.stopPropagation();
				ev.stopImmediatePropagation?.();
				if (!busy) {
					runDirectBranchPreflight(form, saveBtn);
				}
				return;
			}
		}
		const returnCancel = ev.target?.closest?.(
			'[data-ran-booster-return-cancel]'
		);
		const returnPanel = returnCancel?.closest?.(
			'[data-ran-booster-switch-to-branch-panel]'
		);
		if (returnPanel) {
			ev.preventDefault();
			closeSwitchDisclosure(
				returnPanel,
				'package-switch-to-branch',
				resetReturnStep,
				syncSwitchToBranchLocks,
				true
			);
			return;
		}
		const relCancel = ev.target?.closest?.(
			'[data-ran-booster-switch-releases-cancel]'
		);
		const relPanel = relCancel?.closest?.(
			'[data-ran-booster-switch-to-releases-panel]'
		);
		if (relPanel) {
			ev.preventDefault();
			closeSwitchDisclosure(
				relPanel,
				'package-switch-to-releases',
				resetSwitchReleasesStep,
				syncSwitchToReleasesLocks,
				true
			);
		}
	}

	function onClick(ev) {
		const useReleasesButton = ev.target?.closest?.(
			'[data-ran-booster-use-releases][hx-post]'
		);
		if (useReleasesButton && window.htmx) {
			ev.preventDefault();
			return;
		}
		const readinessTrig = ev.target?.closest?.(
			'[data-ran-booster-readiness-session-key] [role="button"][aria-expanded]'
		);
		if (readinessTrig) {
			recordMountedReadinessTrigger(readinessTrig);
		}
		const returnReview = ev.target?.closest?.(
			'[data-ran-booster-return-review]'
		);
		if (returnReview) {
			ev.preventDefault();
			openReturnConfirmDialog(returnReview);
			return;
		}
		const changeBranch = ev.target?.closest?.(
			'[data-ran-booster-return-change-branch]'
		);
		if (changeBranch) {
			const panel = changeBranch.closest?.(
				'[data-ran-booster-switch-to-branch-panel]'
			);
			if (panel) {
				ev.preventDefault();
				resetReturnStep(panel, true);
				return;
			}
		}
		const closePicker = ev.target?.closest?.(
			'[data-ran-booster-return-branch-picker-panel] [data-ran-booster-branch-picker-close]'
		);
		if (closePicker) {
			const picker = closePicker.closest?.(
				'[data-ran-booster-return-branch-picker-panel]'
			);
			if (picker) {
				picker.hidden = true;
			}
			$(
				closePicker.closest?.('.ran-booster-release-return-form'),
				'input[name="target_branch"]'
			)?.focus?.({ preventScroll: true });
			return;
		}
		const returnOpt = ev.target?.closest?.(
			'[data-ran-booster-return-branch-picker-panel] [data-ran-booster-branch-option]'
		);
		if (returnOpt) {
			const form = returnOpt.closest?.(
				'.ran-booster-release-return-form'
			);
			if (form) {
				ev.preventDefault();
				selectReturnBranchOption(form, returnOpt);
				return;
			}
		}
		const cancelDirect = ev.target?.closest?.(
			'[data-ran-booster-branch-switch-cancel]'
		);
		if (cancelDirect) {
			const field = cancelDirect.closest?.(
				'[data-ran-booster-branch-field]'
			);
			const preview = $(
				field,
				'[data-ran-booster-branch-change-preview]'
			);
			const input = $(field, '.ran-booster-branch-input');
			if (preview && input) {
				ev.preventDefault();
				input.value = attr(
					preview,
					'data-ran-booster-saved-branch'
				).trim();
				setDirectBranchError(field, '');
				input.dispatchEvent?.(new Event('input', { bubbles: true }));
				input.dispatchEvent?.(new Event('change', { bubbles: true }));
				input.focus?.({ preventScroll: true });
				return;
			}
		}
		const guideBtn = ev.target?.closest?.(
			'[data-ran-booster-release-setup-guide-open]'
		);
		if (guideBtn) {
			const scope =
				guideBtn.closest?.(
					'[data-ran-booster-switch-to-releases-panel], .ran-booster-readiness-disclosure__body'
				) || document;
			const source =
				$(scope, '[data-ran-booster-release-setup-guide-source]') ||
				$(document, '[data-ran-booster-release-setup-guide-source]');
			const content = $(
				source,
				'[data-ran-booster-release-setup-guide-content]'
			);
			if (source && content) {
				ev.preventDefault();
				if (
					typeof window.ranBoosterOpenDialog === 'function' &&
					window.ranBoosterOpenDialog(guideBtn, content, {
						title: __('Release setup guide', 'ran-booster'),
						size: 'medium',
						closeLabel: __('Close', 'ran-booster'),
						className: 'ran-booster-release-setup-guide-dialog',
					})
				) {
					return;
				}
				source.classList?.remove?.('hide-if-js');
				const details = $(source, 'details');
				if (details) {
					details.open = true;
				}
			}
			return;
		}
		if (
			!ev.metaKey &&
			!ev.ctrlKey &&
			!ev.shiftKey &&
			!ev.altKey &&
			!(typeof ev.button === 'number' && ev.button > 0)
		) {
			const link = ev.target?.closest?.(
				'[data-ran-booster-review-release-link]'
			);
			const trackHost = link
				? $(
						document,
						'[data-ran-booster-ui-disclosure="package-release-track"]'
					)
				: null;
			if (link && trackHost) {
				ev.preventDefault();
				setDisclosureOpen?.(trackHost, true);
				const browser = $(
					trackHost,
					'[data-ran-booster-managed-release-browser]'
				);
				const reduced = Boolean(
					window.matchMedia?.('(prefers-reduced-motion: reduce)')
						?.matches
				);
				(browser || trackHost).scrollIntoView?.({
					behavior: reduced ? 'auto' : 'smooth',
					block: 'nearest',
				});
				(
					$(
						browser,
						'input[name="ran_booster_managed_release_candidate"]:checked, input[name="ran_booster_managed_release_candidate"]:not(:disabled)'
					) ||
					$(
						browser,
						'#ran-booster-managed-release-browser-heading'
					) ||
					disclosureTrigger(trackHost) ||
					$(trackHost, 'summary')
				)?.focus?.({ preventScroll: true });
			}
		}
	}

	function onKeydown(ev) {
		if (ev.key === 'Escape') {
			const picker = ev.target?.closest?.(
				'[data-ran-booster-return-branch-picker-panel]'
			);
			if (picker && !picker.hidden) {
				ev.preventDefault();
				picker.hidden = true;
				$(
					picker.closest?.('.ran-booster-release-return-form'),
					'input[name="target_branch"]'
				)?.focus?.({ preventScroll: true });
				return;
			}
		}
		if (ev.key === 'Enter' || ev.key === ' ') {
			recordMountedReadinessTrigger(
				ev.target?.closest?.(
					'[data-ran-booster-readiness-session-key] [role="button"][aria-expanded]'
				)
			);
		}
	}

	function onChange(ev) {
		const target = ev.target;
		const consent =
			target?.closest?.(
				'#ran-booster-managed-release-form [data-ran-booster-switch-consent]'
			) ||
			target?.closest?.(
				'#ran-booster-switch-dialog-form [data-ran-booster-switch-consent]'
			) ||
			target?.closest?.(
				'#ran-booster-return-dialog-form [data-ran-booster-switch-consent]'
			);
		if (consent) {
			const formId =
				consent.closest?.('form')?.id || consent.parentNode?.id;
			const submit = formId
				? $(document, `button[type="submit"][form="${formId}"]`)
				: null;
			if (submit) {
				submit.disabled = !consent.checked;
			}
			return;
		}
		if (
			target?.matches?.('[data-ran-booster-switch-target-radio]') &&
			target.checked
		) {
			applySwitchDialogChoice(target);
			return;
		}
		const radio = target?.closest?.(
			'input[name="ran_booster_managed_release_candidate"]'
		);
		if (radio && !radio.disabled) {
			const [id, tag, version, rel] = [
				attr(radio, 'data-release-id'),
				attr(radio, 'data-release-tag'),
				attr(radio, 'data-release-version'),
				attr(radio, 'data-release-relationship'),
			];
			if (id && tag) {
				const inspectForm = byId(
					'ran-booster-managed-release-inspect-form'
				);
				for (const [name, value] of [
					['release_id', id],
					['release_tag', tag],
					['release_version', version],
				]) {
					const field = $(inspectForm, `input[name="${name}"]`);
					if (field) {
						field.value = value;
					}
				}
				const review = $(
					document,
					'[data-ran-booster-managed-release-review]'
				);
				if (
					review &&
					!review.disabled &&
					attr(review, 'data-ran-booster-repository-changed') !==
						'1' &&
					attr(review, 'data-ran-booster-working-copy') !== '1'
				) {
					review.textContent = sprintf(
						/* translators: %s: selected release version. */ __(
							'Review %s',
							'ran-booster'
						),
						version
					);
					if (
						attr(review, 'data-ran-booster-switch-locked') !== '1'
					) {
						review.classList?.toggle?.('is-solid', rel === 'newer');
						review.classList?.toggle?.(
							'is-outline',
							rel !== 'newer'
						);
					}
				}
			}
			return;
		}
		if (target?.matches?.('[data-ran-booster-managed-release-channel]')) {
			const form = channelFormFrom(target);
			if (
				!form ||
				target.disabled ||
				form.dataset?.ranBoosterChannelSubmitting === '1'
			) {
				return;
			}
			target.dispatchEvent?.(
				new CustomEvent('ran-booster:ui-switch-update', {
					bubbles: true,
				})
			);
			const next = target.checked ? 'prerelease' : 'stable';
			if (next === form.dataset?.ranBoosterReleaseChannelCurrent) {
				syncPreviewToggleBadge(target, next === 'prerelease', false);
				return;
			}
			form.dataset.ranBoosterChannelSubmitting = '1';
			syncPreviewToggleBadge(target, Boolean(target.checked), true);
			const save = $(form, '[data-ran-booster-toggle-save]');
			if (typeof form.requestSubmit === 'function') {
				form.requestSubmit(save && !save.disabled ? save : undefined);
			} else {
				form.submit();
			}
			return;
		}
		if (target?.matches?.('[data-ran-booster-release-channel]')) {
			const preview =
				target.type === 'checkbox'
					? Boolean(target.checked)
					: target.value === 'prerelease';
			syncPreviewToggleBadge?.(target, preview);
			if (typeof CustomEvent === 'function') {
				target.dispatchEvent?.(
					new CustomEvent('ran-booster:ui-switch-update', {
						bubbles: true,
					})
				);
			}
			const summary = $(
				target.closest?.(
					'#ran-booster-release-track-settings, [data-ran-booster-ui-disclosure="package-release-track"]'
				),
				'[data-ran-booster-release-track-summary]'
			);
			if (summary) {
				summary.textContent = preview
					? summary.dataset?.ranBoosterTrackPreviewLabel ||
						__('Preview track', 'ran-booster')
					: summary.dataset?.ranBoosterTrackStableLabel ||
						__('Stable track', 'ran-booster');
				if (summary.dataset) {
					summary.dataset.ranBoosterTrackShort = preview
						? summary.dataset.ranBoosterTrackPreviewShort ||
							__('Preview', 'ran-booster')
						: summary.dataset.ranBoosterTrackStableShort ||
							__('Stable', 'ran-booster');
				}
			}
			syncUseReleasesState();
			const panel = target.closest?.(
				'[data-ran-booster-switch-to-releases-panel]'
			);
			if (panel) {
				resetSwitchReleasesStep(panel);
				markSwitchReadinessStale(panel);
				const slot = $(
					panel,
					'[data-ran-booster-switch-release-picker-slot]'
				);
				if (slot) {
					window.htmx?.trigger?.(slot, 'htmx:abort');
				}
				triggerSwitchCheck(panel, 'channel');
			}
		}
	}

	function onSubmit(ev) {
		if (ev.defaultPrevented) {
			return;
		}
		const form = ev.target;
		const sub = ev.submitter || null;
		if (
			attr(sub, 'data-ran-booster-switch-locked') === '1' ||
			Boolean($(form, '[data-ran-booster-switch-locked="1"]'))
		) {
			ev.preventDefault();
			ev.stopPropagation();
			return;
		}
		if (form?.matches?.('[data-ran-booster-switch-check-form]')) {
			const panel = form.closest?.(
				'[data-ran-booster-switch-to-releases-panel]'
			);
			if (panel) {
				syncSwitchCheckInputs(panel);
				if (pendingCheckFocus === null) {
					pendingCheckFocus = 'recheck';
				}
			}
			return;
		}
		if (
			form?.matches?.('form.ran-booster-release-channel-form') &&
			form.dataset?.ranBoosterChannelSubmitting !== '1'
		) {
			const input = $(form, '[data-ran-booster-managed-release-channel]');
			if (input) {
				form.dataset.ranBoosterChannelSubmitting = '1';
				syncPreviewToggleBadge(input, Boolean(input.checked), true);
			}
			return;
		}
		if (form?.id !== 'ran-booster-package-edit-form') {
			return;
		}
		if (form.dataset?.ranBoosterBranchSwitchConfirmed === '1') {
			delete form.dataset.ranBoosterBranchSwitchConfirmed;
			return;
		}
		if (
			form.dataset?.ranBoosterBranchSwitchChecking === '1' ||
			attr(sub, 'aria-disabled') === 'true'
		) {
			ev.preventDefault();
			ev.stopPropagation();
			ev.stopImmediatePropagation?.();
			return;
		}
		if (
			sub?.matches?.(
				'[data-ran-booster-branch-lookup], [data-ran-booster-branch-list], [data-ran-booster-branch-option], [name="ran_booster[cancel_branch_switch]"], [name="ran_booster[confirm_branch_switch_submit]"], [name="ran_booster[reinstall_after_save]"]'
			)
		) {
			return;
		}
		const branchInput = readDirectField(form, '.ran-booster-branch-input');
		const field =
			branchInput?.closest?.('[data-ran-booster-branch-field]') ||
			$(document, '[data-ran-booster-branch-field]');
		const preview = $(field, '[data-ran-booster-branch-change-preview]');
		const saved = attr(preview, 'data-ran-booster-saved-branch').trim();
		const changed =
			Boolean(saved) && String(branchInput?.value || '').trim() !== saved;
		if (
			branchInput &&
			preview &&
			(changed ||
				Boolean(
					sub?.matches?.('[data-ran-booster-branch-switch-trigger]')
				)) &&
			!directBranchBlocked(preview, form)
		) {
			ev.preventDefault();
			ev.stopPropagation();
			runDirectBranchPreflight(
				form,
				sub || $(field, '[data-ran-booster-branch-switch-trigger]')
			);
		}
	}

	function onConfigRequest(ev) {
		const elt = ev.detail?.elt || ev.target;
		const params = ev.detail?.parameters;
		if (!params) {
			return;
		}
		if (elt?.matches?.('[data-ran-booster-use-releases]')) {
			const switchForm =
				elt.form ||
				byId(attr(elt, 'form')) ||
				$(
					elt.closest?.(
						'[data-ran-booster-switch-to-releases-panel]'
					),
					'.ran-booster-release-switch-form'
				);
			const panel = elt.closest?.(
				'[data-ran-booster-switch-to-releases-panel]'
			);
			let nonces = {};
			try {
				nonces =
					JSON.parse(
						attr(elt, 'data-ran-booster-switch-preflight-nonces') ||
							'{}'
					) || {};
			} catch {
				nonces = {};
			}
			const channel = selectedChannel(switchForm);
			const release = selectedSwitchRelease(panel);
			params.action =
				attr(elt, 'data-ran-booster-switch-preflight-action') ||
				'ran_booster_release_switch_preflight';
			params._wpnonce =
				typeof nonces[channel] === 'string' ? nonces[channel] : '';
			params.release_channel = channel;
			params.switch_release_choice = 'latest';
			params.is_latest_eligible =
				!release || release.latest_eligible === true ? '1' : '0';
			if (release) {
				params.release_id = String(release.release_id);
				params.release_tag = release.tag;
			}
			return;
		}
		if (elt?.matches?.('.ran-booster-release-return-form')) {
			const panel = elt.closest?.(
				'[data-ran-booster-switch-to-branch-panel]'
			);
			params.action = 'ran_booster_branch_return_preflight';
			params._wpnonce = attr(
				elt,
				'data-ran-booster-return-preflight-nonce'
			);
			params.target_branch = String(
				returnBranchInput(panel)?.value || ''
			).trim();
			params.return_subdirectory = attr(
				panel,
				'data-ran-booster-return-subdirectory'
			);
		}
	}

	function scheduleBusyCancelRollback(ev, elt) {
		const rollback = () => {
			if (ev.defaultPrevented) {
				restoreReadOnlyBusy(elt);
			}
		};
		if (typeof queueMicrotask === 'function') {
			queueMicrotask(rollback);
		} else {
			Promise.resolve().then(rollback);
		}
	}

	function onBeforeRequest(ev) {
		if (ev.defaultPrevented) {
			return;
		}
		const elt = ev.detail?.elt || ev.target;
		if (elt?.matches?.(SAVE_SEL)) {
			const form =
				elt.form ||
				byId(attr(elt, 'form') || 'ran-booster-package-edit-form');
			const busy =
				attr(elt, 'aria-disabled') === 'true' ||
				form?.dataset?.ranBoosterBranchSwitchChecking === '1';
			if (busy || shouldInterceptDirectSave(form)) {
				ev.preventDefault();
				ev.stopPropagation();
				ev.stopImmediatePropagation?.();
				if (!busy) {
					runDirectBranchPreflight(form, elt);
				}
				return;
			}
		}
		if (elt?.matches?.('[data-ran-booster-managed-release-list-form]')) {
			const browser = elt.closest?.(
				'[data-ran-booster-managed-release-browser]'
			);
			browser?.setAttribute('aria-busy', 'true');
			const fieldset = $(
				browser,
				'[data-ran-booster-managed-release-candidates]'
			);
			if (fieldset) {
				fieldset.disabled = true;
			}
			return;
		}
		if (elt?.matches?.('[data-ran-booster-managed-release-inspect-form]')) {
			const review = $(
				document,
				'[data-ran-booster-managed-release-review]'
			);
			if (review?.disabled || attr(review, 'aria-disabled') === 'true') {
				ev.preventDefault();
				return;
			}
			lastDialogTrigger = review;
			setTriggerBusy(
				review,
				true,
				$(elt, '[data-ran-booster-submit-busy-status]')
			);
			scheduleBusyCancelRollback(ev, elt);
			return;
		}
		if (elt?.matches?.('[data-ran-booster-switch-check-form]')) {
			const panel = elt.closest?.(
				'[data-ran-booster-switch-to-releases-panel]'
			);
			$(panel, '[data-ran-booster-switch-check-error]')?.remove?.();
			syncSwitchCheckInputs(panel);
			setSwitchCheckBusy(panel, true);
			return;
		}
		if (elt?.matches?.('[data-ran-booster-use-releases]')) {
			if (elt.disabled || attr(elt, 'aria-disabled') === 'true') {
				ev.preventDefault();
				return;
			}
			const switchForm =
				elt.form ||
				byId(attr(elt, 'form')) ||
				$(
					elt.closest?.(
						'[data-ran-booster-switch-to-releases-panel]'
					),
					'.ran-booster-release-switch-form'
				);
			const mutationError = byId('ran-booster-package-mutation-error');
			if (mutationError) {
				mutationError.hidden = true;
			}
			lastDialogTrigger = elt;
			switchPreflightToken += 1;
			activeSwitchPreflightToken = switchPreflightToken;
			setTriggerBusy(
				elt,
				true,
				$(switchForm, '[data-ran-booster-submit-busy-status]'),
				$$(switchForm, 'input[name="release_channel"]')
			);
			scheduleBusyCancelRollback(ev, elt);
			return;
		}
		if (elt?.matches?.('[data-ran-booster-return-lookup]')) {
			const panel = elt.closest?.(
				'[data-ran-booster-switch-to-branch-panel]'
			);
			setReturnLookupStatus(panel, 'clear', null, '');
			setTriggerBusy(
				elt,
				true,
				$(panel, '[data-ran-booster-submit-busy-status]'),
				[returnBranchInput(panel)]
			);
			scheduleBusyCancelRollback(ev, elt);
			return;
		}
		if (elt?.matches?.('[data-ran-booster-return-branch-list]')) {
			const form = elt.closest?.('.ran-booster-release-return-form');
			const picker = $(
				form,
				'[data-ran-booster-return-branch-picker-panel]'
			);
			const statusEl = $(
				picker,
				'[data-ran-booster-branch-picker-status]'
			);
			const listEl = $(picker, '[data-ran-booster-branch-picker-list]');
			if (picker) {
				picker.hidden = false;
			}
			if (listEl) {
				listEl.replaceChildren();
				listEl.hidden = false;
				listEl.classList?.add?.('is-checking');
			}
			if (statusEl) {
				const msg = __('Listing branches…', 'ran-booster');
				statusEl.classList?.remove?.('is-error');
				statusEl.textContent = msg;
				statusEl.hidden = false;
				window.ranBoosterAnnounce?.(msg, 'polite', statusEl);
			}
			setTriggerBusy(
				elt,
				true,
				$(form, '[data-ran-booster-submit-busy-status]')
			);
			scheduleBusyCancelRollback(ev, elt);
			return;
		}
		if (elt?.matches?.('.ran-booster-release-return-form')) {
			const panel = elt.closest?.(
				'[data-ran-booster-switch-to-branch-panel]'
			);
			const useBtn = $(panel, '[data-ran-booster-use-branch]');
			if (
				!useBtn ||
				useBtn.disabled ||
				attr(useBtn, 'aria-disabled') === 'true'
			) {
				ev.preventDefault();
				return;
			}
			returnPreflightToken += 1;
			activeReturnPreflightToken = returnPreflightToken;
			setReturnLookupStatus(panel, 'clear', null, '');
			setTriggerBusy(
				useBtn,
				true,
				$(elt, '[data-ran-booster-submit-busy-status]'),
				[returnBranchInput(panel)]
			);
			scheduleBusyCancelRollback(ev, elt);
		}
	}

	function onBeforeSwap(ev) {
		const target = ev.detail?.target || ev.detail?.elt || ev.target;
		const requestElt = ev.detail?.requestConfig?.elt || ev.detail?.elt;
		if (
			target?.id === 'ran-booster-release-dialog-host' &&
			requestElt?.matches?.('[data-ran-booster-use-releases]') &&
			activeSwitchPreflightToken !== switchPreflightToken
		) {
			ev.detail.shouldSwap = false;
			target.replaceChildren?.();
			return;
		}
		if (
			target?.matches?.('[data-ran-booster-return-step="confirm"]') &&
			activeReturnPreflightToken !== returnPreflightToken
		) {
			ev.detail.shouldSwap = false;
			return;
		}
		const xhr = ev.detail?.xhr;
		const status = Number(xhr?.status || 0);
		if (ev.detail?.shouldSwap === false || status < 200 || status >= 300) {
			return;
		}
		const body = String(ev.detail?.serverResponse || '');
		if (target?.matches?.('[data-ran-booster-managed-release-results]')) {
			const browser = target.closest?.(
				'[data-ran-booster-managed-release-browser]'
			);
			if (
				!body.includes(
					'data-ran-booster-managed-release-results-fragment'
				)
			) {
				ev.detail.shouldSwap = false;
				showManagedListError(browser, 0);
				return;
			}
			const doc = browser?.ownerDocument || document;
			if (
				browser &&
				doc?.activeElement &&
				browser.contains?.(doc.activeElement)
			) {
				managedFocusHeld.add(browser);
			}
			return;
		}
		const isPanel = target?.matches?.(
			'[data-ran-booster-switch-to-releases-panel]'
		);
		const isPicker = target?.matches?.(
			'[data-ran-booster-switch-release-picker-slot]'
		);
		if (!isPanel && !isPicker) {
			return;
		}
		if (
			isPicker &&
			(ev.detail?.swapOverride === 'none' ||
				xhr?.getResponseHeader?.('HX-Reswap') === 'none')
		) {
			return;
		}
		const panel = isPanel
			? target
			: target.closest?.('[data-ran-booster-switch-to-releases-panel]');
		if (isPicker && isStalePicker(panel)) {
			ev.detail.shouldSwap = false;
			return;
		}
		if (
			!body.includes(
				isPanel
					? 'ran-booster-switch-to-releases-panel'
					: 'data-ran-booster-switch-release-field'
			)
		) {
			ev.detail.shouldSwap = false;
			if (isPanel) {
				pendingCheckFocus = null;
				pendingCheckFocusInPanel = false;
				setSwitchCheckBusy(panel, false);
			}
			showSwitchCheckError(panel, htmxFragmentError(0));
			return;
		}
		if (isPanel) {
			const doc = panel?.ownerDocument || document;
			pendingCheckFocusInPanel = Boolean(
				panel &&
				doc?.activeElement &&
				panel.contains?.(doc.activeElement)
			);
		}
	}

	function onAfterSettle(ev) {
		// In HTMX 2.0.10 outerHTML swaps, detail.target retains the detached original
		// node while detail.elt holds the live settled replacement node.
		const candidate =
			ev.detail?.elt ||
			ev.detail?.target ||
			(ev.target !== document ? ev.target : null);
		const target =
			candidate?.isConnected === false && candidate.id
				? byId(candidate.id) || candidate
				: candidate;
		if (
			['wpbody-content', 'ran-booster-package-edit-region'].includes(
				target?.id
			)
		) {
			initAll();
			return;
		}
		// M5: apply alertdialog role, aria-describedby, and close focus return AFTER
		// enhanced-mutations.js's htmx:afterSwap dialog mounter has mounted the portal.
		if (target?.id === 'ran-booster-release-dialog-host') {
			const isChannelConfirm = Boolean(
				$(target, '[data-ran-booster-channel-confirm-dialog]')
			);
			if (isChannelConfirm) {
				const popup = $(
					document,
					'.ran-booster-ui-dialog-portal .ran-booster-confirm-dialog[role="dialog"]'
				);
				if (popup) {
					popup.setAttribute('role', 'alertdialog');
					if (byId('ran-booster-channel-confirm-description')) {
						popup.setAttribute(
							'aria-describedby',
							'ran-booster-channel-confirm-description'
						);
					}
					$(popup, '[data-ran-booster-dialog-cancel]')?.focus?.({
						preventScroll: true,
					});
				}
			}
			if (typeof window.MutationObserver === 'function') {
				const channelForm = isChannelConfirm
					? $(document, 'form.ran-booster-release-channel-form')
					: null;
				const returnFocusTo = lastDialogTrigger;
				const obs = new window.MutationObserver(() => {
					if (target.children?.length) {
						return;
					}
					obs.disconnect();
					if (
						channelForm?.isConnected &&
						channelForm.dataset?.ranBoosterChannelSubmitting !== '1'
					) {
						(
							$(
								channelForm,
								'[data-ran-booster-ui-switch="release-channel"] button[role="switch"]'
							) ||
							$(
								channelForm,
								'[data-ran-booster-managed-release-channel]'
							)
						)?.focus?.({ preventScroll: true });
						return;
					}
					if (
						!isChannelConfirm &&
						returnFocusTo?.isConnected &&
						!returnFocusTo.disabled
					) {
						const activeDoc =
							returnFocusTo.ownerDocument || document;
						const active = activeDoc?.activeElement;
						if (
							!active ||
							active === activeDoc?.body ||
							active === activeDoc?.documentElement ||
							active.tagName === 'FORM'
						) {
							returnFocusTo.focus?.({ preventScroll: true });
						}
					}
				});
				obs.observe(target, { childList: true });
			}
			return;
		}
		if (target?.id === 'ran-booster-package-mutation-error') {
			const errEl = byId('ran-booster-package-mutation-error');
			if (errEl && !errEl.hidden) {
				errEl.focus?.({ preventScroll: true });
				const text = (errEl.textContent || '').trim();
				if (text) {
					window.ranBoosterAnnounce?.(text, 'assertive', errEl);
				}
			}
			return;
		}
		if (target?.matches?.('[data-ran-booster-managed-release-results]')) {
			const browser = target.closest?.(
				'[data-ran-booster-managed-release-browser]'
			);
			browser?.setAttribute('aria-busy', 'false');
			syncSwitchToBranchLocks(document);
			if (browser && managedFocusHeld.delete(browser)) {
				restorePanelFocus(
					browser,
					() =>
						$(
							target,
							'input[name="ran_booster_managed_release_candidate"]:checked, input[name="ran_booster_managed_release_candidate"]:not(:disabled)'
						),
					true,
					true
				);
			}
			return;
		}
		if (target?.matches?.('[data-ran-booster-switch-to-releases-panel]')) {
			const focusKind = pendingCheckFocus;
			const wasInPanel = pendingCheckFocusInPanel;
			pendingCheckFocus = null;
			pendingCheckFocusInPanel = false;
			const channelInput = $(
				target,
				'[data-ran-booster-release-channel]'
			);
			if (channelInput) {
				syncPreviewToggleBadge(
					channelInput,
					channelInput.type === 'checkbox'
						? Boolean(channelInput.checked)
						: channelInput.value === 'prerelease'
				);
			}
			syncSwitchCheckInputs(target);
			syncUseReleasesState();
			syncSwitchToReleasesLocks(document);
			restorePanelFocus(
				target,
				() => {
					if (focusKind !== 'channel') {
						return $(target, '[data-ran-booster-switch-recheck]');
					}
					const input = $(
						target,
						'[data-ran-booster-release-channel]'
					);
					const ui = input?.id ? byId(`${input.id}-ui`) : null;
					const visibleUi =
						ui && !ui.hidden && !ui.closest?.('[hidden]')
							? ui
							: null;
					(visibleUi || input)?.focus?.({ preventScroll: true });
					if (
						!visibleUi &&
						input &&
						typeof window.CustomEvent === 'function'
					) {
						setTimeout(
							() =>
								input.isConnected !== false &&
								input.dispatchEvent?.(
									new window.CustomEvent(
										'ran-booster:ui-switch-update',
										{
											bubbles: true,
											detail: { restoreFocus: true },
										}
									)
								),
							0
						);
					}
					return null;
				},
				wasInPanel,
				focusKind === 'auto'
			);
			const summary = attr(target, 'data-ran-booster-switch-announce');
			if (summary) {
				window.ranBoosterAnnounce?.(summary, 'polite');
			}
			return;
		}
		if (target?.matches?.('[data-ran-booster-return-lookup-stage]')) {
			applyReturnLookupFragment(
				target.closest?.('[data-ran-booster-switch-to-branch-panel]'),
				$(target, '[data-ran-booster-return-lookup-fragment]'),
				__(
					'The target branch could not be checked. No package was installed and no package settings were changed.',
					'ran-booster'
				)
			);
			target.replaceChildren?.();
			return;
		}
		if (
			target?.matches?.('[data-ran-booster-return-branch-picker-results]')
		) {
			const picker = target.closest?.(
				'[data-ran-booster-return-branch-picker-panel]'
			);
			const ok =
				attr(
					$(
						target,
						'[data-ran-booster-return-branch-picker-fragment]'
					),
					'data-ran-booster-return-branch-list-ok'
				) === '1';
			const statusEl = $(
				target,
				'[data-ran-booster-branch-picker-status]'
			);
			if (picker && statusEl) {
				picker.setAttribute(
					'data-ran-booster-branch-picker-base-status',
					ok ? (statusEl.textContent || '').trim() : ''
				);
				if (!statusEl.hidden && statusEl.textContent?.trim()) {
					window.ranBoosterAnnounce?.(
						statusEl.textContent.trim(),
						ok ? 'polite' : 'assertive',
						statusEl
					);
				}
			}
			if (ok) {
				const filter = $(
					picker,
					'[data-ran-booster-branch-picker-filter]'
				);
				if (filter) {
					filter.value = '';
					filter.focus?.({ preventScroll: true });
				}
			}
			return;
		}
		if (
			target?.matches?.('[data-ran-booster-return-step="confirm"]') &&
			$(target, '[data-ran-booster-return-step-fragment]')
		) {
			const panel = target.closest?.(
				'[data-ran-booster-switch-to-branch-panel]'
			);
			const list = $(target, '[data-ran-booster-return-readiness-list]');
			const hooks = $(
				panel,
				'[data-ran-booster-return-webhook-readiness]'
			);
			if (list && hooks?.children?.length) {
				list.append(
					...Array.from(hooks.children).map((li) =>
						li.cloneNode(true)
					)
				);
			}
			const choose = $(panel, '[data-ran-booster-return-step="choose"]');
			if (choose) {
				choose.hidden = true;
			}
			target.hidden = false;
			$(target, '.ran-booster-return-readiness__heading')?.focus?.({
				preventScroll: true,
			});
		}
	}

	function restoreReadOnlyBusy(elt) {
		if (elt?.matches?.('[data-ran-booster-managed-release-inspect-form]')) {
			setTriggerBusy(
				$(document, '[data-ran-booster-managed-release-review]'),
				false
			);
		} else if (elt?.matches?.('[data-ran-booster-use-releases]')) {
			setTriggerBusy(elt, false);
		} else if (
			elt?.matches?.(
				'[data-ran-booster-return-lookup], [data-ran-booster-return-branch-list]'
			)
		) {
			setTriggerBusy(elt, false);
		} else if (elt?.matches?.('.ran-booster-release-return-form')) {
			setTriggerBusy(
				$(
					elt.closest?.('[data-ran-booster-switch-to-branch-panel]'),
					'[data-ran-booster-use-branch]'
				),
				false
			);
		}
	}

	function onAfterRequest(ev) {
		const elt = ev.detail?.elt || ev.target;
		restoreReadOnlyBusy(elt);
		const channelForm = channelFormFrom(elt);
		if (channelForm) {
			const xhr = ev.detail?.xhr;
			const ok = Boolean(
				xhr &&
				typeof xhr.status === 'number' &&
				xhr.status >= 200 &&
				xhr.status < 300
			);
			const loc = ok ? xhr.getResponseHeader?.('HX-Location') : '';
			if (typeof loc === 'string' && loc.trim() !== '') {
				redirectingChannelForm = channelForm.isConnected
					? channelForm
					: null;
				return;
			}
			if (redirectingChannelForm === channelForm) {
				redirectingChannelForm = null;
			}
			if (channelForm.isConnected) {
				restoreChannelFormState(channelForm, {
					revertSwitch:
						ok &&
						xhr.getResponseHeader?.('HX-Retarget') ===
							'#ran-booster-release-dialog-host',
				});
			}
			return;
		}
		if (redirectingChannelForm && isBodyElt(elt)) {
			const pendingForm = redirectingChannelForm;
			redirectingChannelForm = null;
			if (pendingForm.isConnected) {
				const st = ev.detail?.xhr?.status;
				restoreChannelFormState(pendingForm, {
					failed:
						ev.detail?.successful === false ||
						ev.detail?.failed === true ||
						(typeof st === 'number' && (st < 200 || st >= 400)),
				});
			}
		}
	}

	function onHtmxError(evName, ev) {
		const elt = ev.detail?.elt || ev.target;
		const target = ev.detail?.target;
		restoreReadOnlyBusy(elt);
		const channelForm = channelFormFrom(elt);
		if (channelForm) {
			if (redirectingChannelForm === channelForm) {
				redirectingChannelForm = null;
			}
			restoreChannelFormState(channelForm, { failed: true });
			return;
		}
		if (redirectingChannelForm && isBodyElt(elt)) {
			const pendingForm = redirectingChannelForm;
			redirectingChannelForm = null;
			if (pendingForm.isConnected) {
				restoreChannelFormState(pendingForm, { failed: true });
			}
			return;
		}
		const status = Number(ev.detail?.xhr?.status || 0);
		// M6: single writer for read-only Managed Review inspect transport failures.
		if (
			evName !== 'htmx:sendAbort' &&
			elt?.matches?.('[data-ran-booster-managed-release-inspect-form]')
		) {
			showPackageMutationError(
				htmxFragmentError(
					status,
					__(
						'Booster could not check the selected release. Use Check now and try again.',
						'ran-booster'
					)
				)
			);
			return;
		}
		if (
			evName !== 'htmx:sendAbort' &&
			elt?.matches?.('[data-ran-booster-use-releases]')
		) {
			showPackageMutationError(htmxFragmentError(status));
			return;
		}
		if (
			elt?.matches?.(
				'[data-ran-booster-return-lookup], .ran-booster-release-return-form'
			)
		) {
			if (evName !== 'htmx:sendAbort') {
				const panel = elt.closest?.(
					'[data-ran-booster-switch-to-branch-panel]'
				);
				clearReturnBranchError(panel);
				setReturnLookupStatus(
					panel,
					'error',
					null,
					htmxFragmentError(
						status,
						__(
							'The target branch could not be checked. No package was installed and no package settings were changed.',
							'ran-booster'
						),
						{ branch: true }
					)
				);
			}
			return;
		}
		if (elt?.matches?.('[data-ran-booster-return-branch-list]')) {
			const picker = $(
				elt.closest?.('.ran-booster-release-return-form'),
				'[data-ran-booster-return-branch-picker-panel]'
			);
			const listEl = $(picker, '[data-ran-booster-branch-picker-list]');
			const statusEl = $(
				picker,
				'[data-ran-booster-branch-picker-status]'
			);
			listEl?.classList?.remove?.('is-checking');
			if (evName !== 'htmx:sendAbort') {
				if (listEl) {
					listEl.hidden = true;
				}
				if (statusEl) {
					const msg = htmxFragmentError(
						status,
						__(
							'Booster could not list branches. Type a branch name directly or try again later.',
							'ran-booster'
						),
						{ branch: true }
					);
					statusEl.classList?.add?.('is-error');
					statusEl.textContent = msg;
					statusEl.hidden = false;
					window.ranBoosterAnnounce?.(msg, 'assertive', statusEl);
				}
			}
			return;
		}
		if (
			elt?.matches?.('[data-ran-booster-managed-release-list-form]') ||
			target?.matches?.('[data-ran-booster-managed-release-results]')
		) {
			const browser =
				elt?.closest?.('[data-ran-booster-managed-release-browser]') ||
				target?.closest?.('[data-ran-booster-managed-release-browser]');
			if (evName === 'htmx:sendAbort') {
				browser?.setAttribute('aria-busy', 'false');
				const fs = $(
					browser,
					'[data-ran-booster-managed-release-candidates]'
				);
				if (fs) {
					fs.disabled = false;
				}
			} else {
				showManagedListError(browser, status);
			}
			return;
		}
		const isCheck =
			elt?.matches?.('[data-ran-booster-switch-check-form]') ||
			target?.matches?.('[data-ran-booster-switch-to-releases-panel]');
		const isPicker =
			elt?.matches?.('[data-ran-booster-switch-release-picker-slot]') ||
			target?.matches?.('[data-ran-booster-switch-release-picker-slot]');
		if (isCheck || isPicker) {
			const panel =
				(target?.matches?.(
					'[data-ran-booster-switch-to-releases-panel]'
				)
					? target
					: null) ||
				elt?.closest?.('[data-ran-booster-switch-to-releases-panel]') ||
				target?.closest?.(
					'[data-ran-booster-switch-to-releases-panel]'
				);
			if (isCheck) {
				setSwitchCheckBusy(panel, false);
			}
			if (
				evName === 'htmx:sendAbort' ||
				(isPicker && isStalePicker(panel))
			) {
				return;
			}
			if (isCheck) {
				pendingCheckFocus = null;
				pendingCheckFocusInPanel = false;
			}
			showSwitchCheckError(panel, htmxFragmentError(status));
		}
	}

	if (document && !boundDocs.has(document)) {
		boundDocs.add(document);
		if (typeof window.MutationObserver === 'function') {
			new window.MutationObserver(syncUseReleasesState).observe(
				document.documentElement,
				{
					attributes: true,
					attributeFilter: ['data-ran-booster-use-releases-ready'],
					subtree: true,
				}
			);
		}
		listen('click', onCaptureClick, true);
		listen('click', onClick);
		listen('keydown', onKeydown);
		listen('input', (ev) => {
			const filter = ev.target?.closest?.(
				'[data-ran-booster-return-branch-picker-panel] [data-ran-booster-branch-picker-filter]'
			);
			if (filter) {
				filterReturnBranchRows(
					filter.closest?.(
						'[data-ran-booster-return-branch-picker-panel]'
					),
					filter.value
				);
			}
		});
		listen('change', onChange);
		listen('submit', onSubmit, true);
		listen('htmx:configRequest', onConfigRequest);
		listen('htmx:beforeRequest', onBeforeRequest, true);
		listen('htmx:beforeSwap', onBeforeSwap);
		listen('htmx:afterSettle', onAfterSettle);
		listen('htmx:afterRequest', onAfterRequest);
		[
			'htmx:responseError',
			'htmx:sendError',
			'htmx:timeout',
			'htmx:swapError',
			'htmx:onLoadError',
			'htmx:sendAbort',
		].forEach((evName) => listen(evName, (ev) => onHtmxError(evName, ev)));
		listen('htmx:beforeHistorySave', () => releaseAllSwitchLocks(document));
		listen('htmx:historyRestore', () => {
			releaseAllSwitchLocks(document);
			initAll();
		});
	}

	initAll();
})();
